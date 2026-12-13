<?php

namespace MediaWiki\Extension\FediFeeds\Tests;

use Femiwiki\HttpSignatures\Cavage;
use Femiwiki\HttpSignatures\Digest;
use Femiwiki\HttpSignatures\Signature;
use MediaWiki\Extension\FediFeeds\Signatures\LocalKey;
use MediaWiki\Extension\FediFeeds\Signatures\LocalKeyStore;
use MediaWiki\Extension\FediFeeds\Signatures\RemoteKeys;
use MediaWiki\Extension\FediFeeds\Signatures\SignedFetch;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWikiUnitTestCase;
use StatusValue;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @covers \MediaWiki\Extension\FediFeeds\Signatures\RemoteKeys
 * @covers \MediaWiki\Extension\FediFeeds\Signatures\SignedFetch
 */
class RemoteKeysTest extends MediaWikiUnitTestCase {

	private const KEY_ID = 'https://remote.example/users/a#main-key';
	private const OWNER = 'https://remote.example/users/a';
	private const NOW = 1792320000;
	private const INSTANCE_KEY_ID = 'https://fedi.example.org/actors/wiki#main-key';

	private static function newKeyPair(): array {
		$key = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
		openssl_pkey_export( $key, $private );
		return [ $private, openssl_pkey_get_details( $key )['key'] ];
	}

	private const KEY_DOCUMENT_ID = 'https://remote.example/keys/a';

	private static function newActor( string $publicKeyPem, string $keyId = self::KEY_ID ): array {
		return [
			'id' => self::OWNER,
			'type' => 'Person',
			'publicKey' => [ 'id' => $keyId, 'owner' => self::OWNER, 'publicKeyPem' => $publicKeyPem ],
		];
	}

	private static function newKeyDocument( string $publicKeyPem, string $owner = self::OWNER ): array {
		return [ 'id' => self::KEY_DOCUMENT_ID, 'owner' => $owner, 'publicKeyPem' => $publicKeyPem ];
	}

	/**
	 * @param array[] $documents What each fetch answers, in turn
	 * @param int &$fetches
	 */
	private function newRemoteKeys( array $documents, ?int &$fetches = 0 ): RemoteKeys {
		$fetches = 0;
		return new class (
			$this->createNoOpMock( SignedFetch::class ),
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			$documents,
			$fetches
		) extends RemoteKeys {
			public int $refreshes = 0;

			public function __construct( $http, $cache, private array $documents, private int &$fetches ) {
				parent::__construct( $http, $cache );
			}

			public function fetchDocument( string $url ): mixed {
				return $this->documents[$this->fetches++] ?? null;
			}

			public function getKey( string $keyId, bool $fresh = false ): ?array {
				$this->refreshes += $fresh ? 1 : 0;
				return parent::getKey( $keyId, $fresh );
			}
		};
	}

	private static function newSignedPost(
		string $privateKeyPem, string $body, string $keyId = self::KEY_ID
	): array {
		$headers = [
			'host' => 'fedi.example.org',
			'date' => gmdate( 'D, d M Y H:i:s \G\M\T', self::NOW ),
			'digest' => Digest::of( $body ),
		];
		$headers['signature'] = Cavage::sign( 'POST', '/actors/inbox', $headers, $keyId, $privateKeyPem );
		return $headers;
	}

	public function testVerifyReturnsTheOwner() {
		[ $private, $public ] = self::newKeyPair();
		$keys = $this->newRemoteKeys( [ self::newActor( $public ) ], $fetches );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertSame( self::OWNER, $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( self::OWNER, $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( 1, $fetches, 'the key is cached' );
	}

	public function testVerifyRetriesWithAFreshKey() {
		[ $private, $public ] = self::newKeyPair();
		$stale = self::newKeyPair()[1];
		$keys = $this->newRemoteKeys( [ self::newActor( $stale ), self::newActor( $public ) ], $fetches );
		// Cached by an earlier request
		$keys->getKey( self::KEY_ID );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertSame( self::OWNER, $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( 2, $fetches );
	}

	public function testVerifyDoesNotRefetchAKeyJustFetched() {
		[ $private ] = self::newKeyPair();
		$other = self::newKeyPair()[1];
		$keys = $this->newRemoteKeys( [ self::newActor( $other ), self::newActor( $other ) ], $fetches );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( 1, $fetches );
		$this->assertSame( 0, $keys->refreshes );
	}

	public function testVerifyDoesNotRefetchAMissingKey() {
		[ $private ] = self::newKeyPair();
		$keys = $this->newRemoteKeys( [], $fetches );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( 1, $fetches, 'a key that could not be fetched is not asked for again' );
		$this->assertSame( 0, $keys->refreshes );
	}

	public function testVerifyRefetchesAKeyOnceAWhile() {
		[ $private ] = self::newKeyPair();
		$other = self::newKeyPair()[1];
		$keys = $this->newRemoteKeys( array_fill( 0, 5, self::newActor( $other ) ) );
		$keys->getKey( self::KEY_ID );
		$headers = self::newSignedPost( $private, '{}' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		}
		$this->assertSame( 1, $keys->refreshes );
	}

	public function testVerifyTakesAKeyDocumentThatTheOwnerLists() {
		[ $private, $public ] = self::newKeyPair();
		$keys = $this->newRemoteKeys(
			[ self::newKeyDocument( $public ), self::newActor( $public, self::KEY_DOCUMENT_ID ) ], $fetches );
		$headers = self::newSignedPost( $private, '{}', self::KEY_DOCUMENT_ID );
		$this->assertSame( self::OWNER, $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
		$this->assertSame( 2, $fetches, 'the key document and its owner' );
	}

	public static function provideUnconfirmedOwner(): iterable {
		yield 'owner on another host' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public, 'https://other.example/users/a' ),
			[ 'id' => 'https://other.example/users/a' ] + self::newActor( $public, self::KEY_DOCUMENT_ID ),
		] ];
		yield 'owner over http' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public, 'http://remote.example/users/a' ),
			[ 'id' => 'http://remote.example/users/a' ] + self::newActor( $public, self::KEY_DOCUMENT_ID ),
		] ];
		yield 'owner without the key' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public ),
			self::newActor( $public ),
		] ];
		yield 'owner with another key under that id' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public ),
			self::newActor( $other, self::KEY_DOCUMENT_ID ),
		] ];
		yield 'owner document that is another actor' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public ),
			[ 'id' => 'https://remote.example/users/b' ] + self::newActor( $public, self::KEY_DOCUMENT_ID ),
		] ];
		yield 'owner document that is the key document' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public ),
			self::newKeyDocument( $public ),
		] ];
		yield 'owner not found' => [ static fn ( $public, $other ) => [
			self::newKeyDocument( $public ),
		] ];
	}

	/**
	 * @dataProvider provideUnconfirmedOwner
	 */
	public function testVerifyRefusesAKeyDocumentWithAnUnconfirmedOwner( callable $documents ) {
		[ $private, $public ] = self::newKeyPair();
		$keys = $this->newRemoteKeys( $documents( $public, self::newKeyPair()[1] ) );
		$headers = self::newSignedPost( $private, '{}', self::KEY_DOCUMENT_ID );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
	}

	public function testVerifyRefusesAnActorDocumentForAnotherActor() {
		[ $private, $public ] = self::newKeyPair();
		$actor = [ 'id' => 'https://remote.example/users/b' ] + self::newActor( $public );
		$keys = $this->newRemoteKeys( [ $actor, $actor ] );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{}', self::NOW ) );
	}

	public function testVerifyRefuses() {
		[ $private, $public ] = self::newKeyPair();
		$keys = $this->newRemoteKeys( [ self::newActor( $public ), self::newActor( $public ) ] );
		$headers = self::newSignedPost( $private, '{}' );
		$this->assertNull( $keys->verify( 'POST', '/actors/category_1/inbox', $headers, '{}', self::NOW ),
			'another target' );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', $headers, '{"a":1}', self::NOW ), 'another body' );
		$this->assertNull( $keys->verify( 'POST', '/actors/inbox', [], '{}', self::NOW ), 'no signature' );
	}

	public function testMissIsCached() {
		$keys = $this->newRemoteKeys( [ null, null ], $fetches );
		$this->assertNull( $keys->getKey( self::KEY_ID ) );
		$this->assertNull( $keys->getKey( self::KEY_ID ) );
		$this->assertSame( 1, $fetches, 'a key that could not be fetched is not asked for again' );
		$this->assertNull( $keys->getKey( self::KEY_ID, true ) );
		$this->assertSame( 2, $fetches, 'unless fresh' );
	}

	public function testFetchDocumentIsSignedAsTheInstanceActor() {
		[ $private, $public ] = self::newKeyPair();
		$headers = [];
		$request = $this->createMock( MWHttpRequest::class );
		$request->method( 'setHeader' )->willReturnCallback( static function ( $name, $value ) use ( &$headers ) {
			$headers[strtolower( $name )] = $value;
		} );
		$request->method( 'execute' )->willReturn( StatusValue::newGood() );
		$request->method( 'getContent' )->willReturn( json_encode( self::newActor( $public ) ) );
		$http = $this->createMock( HttpRequestFactory::class );
		$http->expects( $this->once() )->method( 'create' )
			->with( 'https://remote.example/users/a?page=1', $this->callback(
				static fn ( $options ) => $options['method'] === 'GET'
			) )
			->willReturn( $request );
		$localKeyStore = $this->createMock( LocalKeyStore::class );
		$localKeyStore->method( 'getKey' )->willReturn( new LocalKey( $private ) );
		$keys = new RemoteKeys( new SignedFetch( $http, $localKeyStore, self::INSTANCE_KEY_ID ),
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );

		$document = $keys->fetchDocument( 'https://remote.example/users/a?page=1#main-key' );
		$this->assertSame( self::OWNER, $document['id'] );
		$this->assertSame( 'application/activity+json, application/ld+json', $headers['accept'] );
		$this->assertSame( 'remote.example', $headers['host'] );
		$parsed = Signature::parse( $headers['signature'] );
		$this->assertNotNull( $parsed );
		$this->assertSame( self::INSTANCE_KEY_ID, $parsed->keyId );
		$this->assertSame( 'rsa-sha256', $parsed->algorithm );
		$this->assertSame( [ '(request-target)', 'host', 'date' ], $parsed->headers );
		$this->assertNull( $parsed->check( 'GET', $headers, '', time() ) );
		$string = Cavage::signingString( 'GET', '/users/a?page=1', $headers, $parsed->headers );
		$this->assertStringStartsWith( "(request-target): get /users/a?page=1\nhost: remote.example\ndate: ",
			$string );
		$this->assertTrue( $parsed->verify( 'GET', '/users/a?page=1', $headers, $public ) );
	}

	public function testFetchDocumentSkipsWhatIsNotHttps() {
		$keys = new RemoteKeys(
			new SignedFetch( $this->createNoOpMock( HttpRequestFactory::class ),
				$this->createNoOpMock( LocalKeyStore::class ), self::INSTANCE_KEY_ID ),
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] )
		);
		$this->assertNull( $keys->fetchDocument( 'http://remote.example/users/a' ) );
	}

	public static function provideFindKey(): iterable {
		$key = [ 'id' => self::KEY_ID, 'owner' => self::OWNER, 'publicKeyPem' => 'PEM' ];
		$found = [ 'pem' => 'PEM', 'owner' => self::OWNER ];
		yield 'actor' => [ [ 'publicKey' => $key ], $found ];
		yield 'key document' => [ $key, $found ];
		yield 'list of keys' => [ [ 'publicKey' => [ [ 'id' => 'other' ] + $key, $key ] ], $found ];
		yield 'other id' => [ [ 'publicKey' => [ 'id' => 'other' ] + $key ], null ];
		yield 'no owner' => [ [ 'publicKey' => [ 'id' => self::KEY_ID, 'publicKeyPem' => 'PEM' ] ], null ];
		yield 'not JSON' => [ null, null ];
	}

	/**
	 * @dataProvider provideFindKey
	 */
	public function testFindKey( mixed $document, ?array $expected ) {
		$this->assertSame( $expected, RemoteKeys::findKey( $document, self::KEY_ID ) );
	}
}

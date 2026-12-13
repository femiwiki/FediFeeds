<?php

namespace MediaWiki\Extension\FediFeeds\Signatures;

use Femiwiki\HttpSignatures\Cavage;
use Femiwiki\HttpSignatures\Signature;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * Fetches and caches remote actors' public keys, and verifies requests signed with them
 */
class RemoteKeys {

	/** How long a key that could not be fetched is not asked for again */
	private const MISS_TTL = 300;

	/** @var array<string,mixed> Documents fetched during this request, by URL */
	private array $fetched = [];

	/** Whether the last getKey() fetched the key rather than read it from the cache */
	private bool $keyFetched = false;

	public function __construct(
		private readonly SignedFetch $signedFetch,
		private readonly WANObjectCache $cache,
	) {
	}

	/**
	 * The actor id that signed the request, or null if the signature is not good.
	 *
	 * @param string $method
	 * @param string $target The path and query the sender signed
	 * @param array<string,string> $headers Keyed by lower-case name
	 * @param string $body
	 * @param int|null $now Unix time, for tests
	 * @return string|null
	 */
	public function verify(
		string $method, string $target, array $headers, string $body, ?int $now = null
	): ?string {
		$parsed = Signature::parse( $headers['signature'] ?? '' );
		if ( $parsed === null || $parsed->check( $method, $headers, $body, $now ?? time() ) !== null ) {
			return null;
		}
		$string = Cavage::signingString( $method, $target, $headers, $parsed->headers );
		if ( $string === null ) {
			return null;
		}
		$key = $this->getKey( $parsed->keyId );
		if ( $key && Cavage::verify( $string, $parsed->signature, $key['pem'] ) ) {
			return $key['owner'];
		}
		// A key read from the cache may be one the remote has since replaced, so it is fetched
		// again, but not when it was fetched just now, nor more than once a while for one key
		if ( !$key || $this->keyFetched || !$this->mayRefresh( $parsed->keyId ) ) {
			return null;
		}
		$key = $this->getKey( $parsed->keyId, true );
		if ( $key && Cavage::verify( $string, $parsed->signature, $key['pem'] ) ) {
			return $key['owner'];
		}
		return null;
	}

	/**
	 * Whether a key may be fetched again in place of the cached one, which is allowed once per
	 * MISS_TTL, so bad signatures with the key id do not make a fetch each.
	 */
	private function mayRefresh( string $keyId ): bool {
		$cacheKey = $this->cache->makeGlobalKey( 'fedifeeds-remote-key-refresh', sha1( $keyId ) );
		if ( $this->cache->get( $cacheKey ) ) {
			return false;
		}
		$this->cache->set( $cacheKey, 1, self::MISS_TTL );
		return true;
	}

	/**
	 * @param string $keyId
	 * @param bool $fresh Skip the cache, for a remote that changed its key
	 * @return array{pem: string, owner: string}|null
	 */
	public function getKey( string $keyId, bool $fresh = false ): ?array {
		$cacheKey = $this->makeCacheKey( $keyId );
		$this->keyFetched = false;
		if ( $fresh ) {
			$this->cache->delete( $cacheKey );
		}
		$key = $this->cache->getWithSetCallback( $cacheKey, WANObjectCache::TTL_DAY,
			function ( $old, &$ttl ) use ( $keyId ) {
				$this->keyFetched = true;
				$key = $this->findOwnedKey( $keyId );
				if ( !$key ) {
					$ttl = self::MISS_TTL;
				}
				// WANObjectCache does not store false, so a miss is cached as null
				return $key;
			}
		);
		return is_array( $key ) ? $key : null;
	}

	/**
	 * The key with that id, fetched, when its owner is confirmed: the key came from the owner's
	 * own document, or else the owner, on the same host as the key, lists the same key.
	 *
	 * @param string $keyId
	 * @return array{pem: string, owner: string}|null
	 */
	private function findOwnedKey( string $keyId ): ?array {
		$url = explode( '#', $keyId, 2 )[0];
		$document = $this->fetchDocument( $keyId );
		$key = self::findKey( $document, $keyId );
		if ( !$key ) {
			return null;
		}
		$owner = $key['owner'];
		if ( $owner === $url ) {
			return is_array( $document ) && ( $document['id'] ?? null ) === $owner ? $key : null;
		}
		if ( !self::isSameOrigin( $url, $owner ) ) {
			return null;
		}
		$actor = $this->fetchDocument( $owner );
		if ( !is_array( $actor ) || ( $actor['id'] ?? null ) !== $owner || !isset( $actor['publicKey'] ) ) {
			return null;
		}
		return self::findKey( $actor, $keyId ) === $key ? $key : null;
	}

	/**
	 * Whether two https URLs have the same scheme, host and port.
	 */
	private static function isSameOrigin( string $a, string $b ): bool {
		$origin = static function ( string $url ): ?string {
			$parts = parse_url( $url );
			if ( !is_array( $parts ) || ( $parts['scheme'] ?? null ) !== 'https' || !isset( $parts['host'] ) ) {
				return null;
			}
			return strtolower( $parts['host'] ) . ':' . ( $parts['port'] ?? 443 );
		};
		$originA = $origin( $a );
		return $originA !== null && $originA === $origin( $b );
	}

	/**
	 * Drops a cached key, for an actor that was deleted.
	 */
	public function forget( string $keyId ): void {
		$this->cache->delete( $this->makeCacheKey( $keyId ) );
	}

	private function makeCacheKey( string $keyId ): string {
		return $this->cache->makeGlobalKey( 'fedifeeds-remote-key', sha1( $keyId ) );
	}

	/**
	 * The ActivityPub document at an https URL, without its fragment: an actor, or a key. The
	 * GET is signed, for a server that refuses unsigned ones.
	 */
	public function fetchDocument( string $url ): mixed {
		$url = explode( '#', $url, 2 )[0];
		if ( parse_url( $url, PHP_URL_SCHEME ) !== 'https' ) {
			return null;
		}
		$request = $this->signedFetch->newRequest( $url, __METHOD__ );
		if ( !$request->execute()->isOK() ) {
			return null;
		}
		$document = json_decode( $request->getContent(), true );
		$this->fetched[$url] = $document;
		return $document;
	}

	/**
	 * The document fetched from the URL during this request, if one was, such as the actor
	 * document a signature's key came from.
	 */
	public function getFetchedDocument( string $url ): mixed {
		return $this->fetched[explode( '#', $url, 2 )[0]] ?? null;
	}

	/**
	 * The key with that id in an actor document or a key document.
	 *
	 * @param mixed $document
	 * @param string $keyId
	 * @return array{pem: string, owner: string}|null
	 */
	public static function findKey( mixed $document, string $keyId ): ?array {
		if ( !is_array( $document ) ) {
			return null;
		}
		$keys = $document['publicKey'] ?? $document;
		$keys = is_array( $keys ) && array_is_list( $keys ) ? $keys : [ $keys ];
		foreach ( $keys as $key ) {
			if ( is_array( $key ) && ( $key['id'] ?? null ) === $keyId
				&& is_string( $key['publicKeyPem'] ?? null ) && is_string( $key['owner'] ?? null )
			) {
				return [ 'pem' => $key['publicKeyPem'], 'owner' => $key['owner'] ];
			}
		}
		return null;
	}
}

<?php

namespace MediaWiki\Extension\FediFeeds\Tests;

use Femiwiki\ActivityPubKeys\DocumentFetcher;
use Femiwiki\ActivityPubKeys\RemoteKeys;
use Femiwiki\ActivityPubKeys\Verifier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use MediaWiki\Extension\FediFeeds\DeliveryJob;
use MediaWiki\Extension\FediFeeds\Feed;
use MediaWiki\Extension\FediFeeds\FetchActorJob;
use MediaWiki\Extension\FediFeeds\Followers;
use MediaWiki\Extension\FediFeeds\Item;
use MediaWiki\Extension\FediFeeds\PurgeActorJob;
use MediaWiki\Extension\FediFeeds\Quotes;
use MediaWiki\Extension\FediFeeds\Reactions;
use MediaWiki\Extension\FediFeeds\RemoteActors;
use MediaWiki\Extension\FediFeeds\Rest\FeedInboxHandler;
use MediaWiki\Extension\FediFeeds\Rest\FollowersHandler;
use MediaWiki\Extension\FediFeeds\Rest\InboxHandler;
use MediaWiki\Extension\FediFeeds\Rest\QuoteAuthorizationHandler;
use MediaWiki\Extension\FediFeeds\Signatures\WANCacheAdapter;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWikiIntegrationTestCase;
use MockHttpTrait;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @covers \MediaWiki\Extension\FediFeeds\Rest\InboxHandler
 * @covers \MediaWiki\Extension\FediFeeds\Rest\FeedInboxHandler
 * @covers \MediaWiki\Extension\FediFeeds\Rest\FollowersHandler
 * @covers \MediaWiki\Extension\FediFeeds\Rest\QuoteAuthorizationHandler
 * @covers \MediaWiki\Extension\FediFeeds\Followers
 * @covers \MediaWiki\Extension\FediFeeds\PurgeActorJob
 * @covers \MediaWiki\Extension\FediFeeds\Quotes
 * @covers \MediaWiki\Extension\FediFeeds\Reactions
 * @covers \MediaWiki\Extension\FediFeeds\RemoteActors
 * @covers \MediaWiki\Extension\FediFeeds\FetchActorJob
 * @covers \MediaWiki\Extension\FediFeeds\Notes
 * @covers \MediaWiki\Extension\FediFeeds\Signatures\GoneActors
 * @group Database
 */
class InboxTest extends MediaWikiIntegrationTestCase {
	use HandlerTestTrait;
	use MockHttpTrait;

	private const REMOTE = 'https://remote.example/users/a';
	private const POST = 'https://remote.example/users/a/statuses/1';
	private const REQUEST = 'https://remote.example/users/a/quote_requests/1';
	public const SHARED_INBOX = 'https://remote.example/inbox';

	/**
	 * What the mock Verifier and DocumentFetcher return: the signer, the target it was asked
	 * about, the actor document fetched for the signature, and the one fetch() gives
	 *
	 * @var array{target: ?string, signer: ?string, fetched: ?array, document: ?array}
	 */
	private array $keys;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			'CanonicalServer' => 'https://wiki.example.org',
			'FediFeedsActorBase' => 'https://fedi.example.org/actors/',
			'FediFeedsInteractions' => true,
		] );
		$this->keys = [ 'target' => null, 'signer' => self::REMOTE, 'fetched' => null, 'document' => null ];
	}

	private function newDocumentFetcher(): DocumentFetcher {
		return new class (
			$this->createNoOpMock( ClientInterface::class ),
			new HttpFactory(),
			$this->keys
		) extends DocumentFetcher {
			public function __construct( $client, $requestFactory, private array &$keys ) {
				parent::__construct( $client, $requestFactory );
			}

			public function getFetched( string $url ): mixed {
				return $this->keys['fetched'];
			}

			public function fetch( string $url ): mixed {
				return $this->keys['document'] ?? [
					'id' => $url,
					'inbox' => "$url/inbox",
					'endpoints' => [ 'sharedInbox' => InboxTest::SHARED_INBOX ],
				];
			}
		};
	}

	private function newVerifier(): Verifier {
		$keys = new RemoteKeys(
			$this->newDocumentFetcher(),
			new WANCacheAdapter( new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) )
		);
		return new class ( $keys, $this->keys ) extends Verifier {
			public function __construct( $keys, private array &$fake ) {
				parent::__construct( $keys );
			}

			public function verify(
				string $method, string $target, array $headers, string $body, ?int $now = null
			): ?string {
				if ( $this->fake['signer'] === 'throw' ) {
					throw new RuntimeException( 'verify() should not be called' );
				}
				$this->fake['target'] = $target;
				return $this->fake['signer'];
			}
		};
	}

	private function getFollowers(): Followers {
		return $this->getServiceContainer()->getService( 'FediFeeds.Followers' );
	}

	private function getQuotes(): Quotes {
		return $this->getServiceContainer()->getService( 'FediFeeds.Quotes' );
	}

	private function getReactions(): Reactions {
		return $this->getServiceContainer()->getService( 'FediFeeds.Reactions' );
	}

	private function getRemoteActors(): RemoteActors {
		return $this->getServiceContainer()->getService( 'FediFeeds.RemoteActors' );
	}

	private function newCategory(): Feed {
		$this->editPage( 'Category:Posts', '{{FEDIFEEDSNAME:Posts}}' );
		$this->runDeferredUpdates();
		return new Feed( 'category', $this->getServiceContainer()->getPageStore()->getPageByText( 'Category:Posts' ) );
	}

	private function post( array $activity, ?string $handle ) {
		$services = $this->getServiceContainer();
		$path = $handle === null ? 'inbox' : "$handle/inbox";
		$class = $handle === null ? InboxHandler::class : FeedInboxHandler::class;
		return $this->executeHandler(
			new $class( $services->getService( 'FediFeeds.Notes' ), $services->getService( 'FediFeeds.FeedLookup' ),
				$this->newVerifier(), $this->newDocumentFetcher(), $this->getFollowers(), $this->getQuotes(),
				$services->getJobQueueGroup(), $this->getReactions(), $this->getRemoteActors() ),
			new RequestData( [
				'method' => 'POST',
				'uri' => new Uri( "https://fedi.example.org/rest.php/fedifeeds/actors/$path" ),
				'pathParams' => $handle === null ? [] : [ 'handle' => $handle ],
				'headers' => [ 'Content-Type' => 'application/activity+json' ],
				'bodyContents' => json_encode( $activity ),
			] )
		);
	}

	private static function newFollow( Feed $feed ): array {
		return [
			'id' => self::REMOTE . '#follows/1',
			'type' => 'Follow',
			'actor' => self::REMOTE,
			'object' => 'https://fedi.example.org/actors/' . $feed->getHandle(),
		];
	}

	public function testFollowIsStoredAndAccepted() {
		$feed = $this->newCategory();
		$response = $this->post( self::newFollow( $feed ), $feed->getHandle() );
		$this->assertSame( 202, $response->getStatusCode() );
		$this->assertSame( '/actors/' . $feed->getHandle() . '/inbox', $this->keys['target'] );
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
		$this->runDeferredUpdates();
		$this->assertSame( 1, $this->getServiceContainer()->getJobQueueGroup()->get( DeliveryJob::TYPE )->getSize() );
	}

	public function testFollowOfALanguageIsItsOwn() {
		$base = $this->newCategory();
		$feed = $base->withLanguage( 'en' );
		$this->assertSame( 202, $this->post( self::newFollow( $feed ), $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
		$this->assertSame( 0, $this->getFollowers()->count( $base ) );
		$this->runDeferredUpdates();
		$queue = $this->getServiceContainer()->getJobQueueGroup()->get( DeliveryJob::TYPE );
		$jobs = iterator_to_array( $queue->getAllQueuedJobs(), false );
		$this->assertCount( 1, $jobs );
		$this->assertSame( 'https://fedi.example.org/actors/' . $feed->getHandle(),
			$jobs[0]->getParams()['activity']['actor'] );

		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newFollow( $feed ) ];
		$this->assertSame( 202, $this->post( $undo, null )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
	}

	public function testSharedInboxTakesTheSameFollow() {
		$feed = $this->newCategory();
		$this->assertSame( 202, $this->post( self::newFollow( $feed ), null )->getStatusCode() );
		$this->assertSame( '/actors/inbox', $this->keys['target'] );
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
	}

	public function testUndoRemovesTheFollow() {
		$feed = $this->newCategory();
		$this->post( self::newFollow( $feed ), $feed->getHandle() );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newFollow( $feed ) ];
		$this->assertSame( 202, $this->post( $undo, $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
	}

	public static function provideInstanceActorInbox(): iterable {
		yield 'shared inbox' => [ null ];
		yield 'its own path' => [ 'wiki' ];
	}

	/**
	 * @dataProvider provideInstanceActorInbox
	 */
	public function testActivitiesToTheInstanceActorAreDropped( ?string $handle ) {
		$feed = $this->newCategory();
		$follow = [
			'id' => self::REMOTE . '#follows/2',
			'type' => 'Follow',
			'actor' => self::REMOTE,
			'object' => 'https://fedi.example.org/actors/wiki',
		];
		$this->assertSame( 202, $this->post( $follow, $handle )->getStatusCode() );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => $follow ];
		$this->assertSame( 202, $this->post( $undo, $handle )->getStatusCode() );
		$create = [
			'type' => 'Create',
			'actor' => self::REMOTE,
			'to' => [ 'https://fedi.example.org/actors/wiki' ],
			'object' => [ 'id' => self::POST, 'type' => 'Note', 'content' => 'Hi' ],
		];
		$this->assertSame( 202, $this->post( $create, $handle )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
		$this->assertFalse( $this->getFollowers()->isFollower( self::REMOTE ) );
		$this->runDeferredUpdates();
		$this->assertSame( 0, $this->getServiceContainer()->getJobQueueGroup()->get( DeliveryJob::TYPE )->getSize() );
	}

	public function testBadSignature() {
		$feed = $this->newCategory();
		$this->keys['signer'] = null;
		$this->assertSame( 401, $this->post( self::newFollow( $feed ), $feed->getHandle() )->getStatusCode() );
		$this->keys['signer'] = 'https://other.example/users/b';
		$this->assertSame( 401, $this->post( self::newFollow( $feed ), $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
	}

	public function testDeleteFromANonFollowerIsDroppedUnverified() {
		$this->keys['signer'] = 'throw';
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
	}

	/**
	 * Answers each fetch of an actor with the status, and counts the fetches.
	 */
	private function setRemoteStatus( int $status, ?int &$fetches = 0 ): void {
		$fetches = 0;
		$handler = static function () use ( $status, &$fetches ) {
			$fetches++;
			return Create::promiseFor( new Response( $status ) );
		};
		$http = $this->createMock( HttpRequestFactory::class );
		$http->method( 'createGuzzleClient' )->willReturn( new Client( [ 'handler' => $handler ] ) );
		$this->setService( 'HttpRequestFactory', $http );
	}

	private function newOtherCategory(): Feed {
		$this->editPage( 'Category:News', '{{FEDIFEEDSNAME:News}}' );
		$this->runDeferredUpdates();
		return new Feed( 'category', $this->getServiceContainer()->getPageStore()->getPageByText( 'Category:News' ) );
	}

	private function runPurges(): void {
		$this->runJobs( [ 'minJobs' => 0 ], [ 'type' => PurgeActorJob::TYPE ] );
	}

	public function testDeleteFromANonFollowerFetchesNothing() {
		$this->setRemoteStatus( 410, $fetches );
		$this->keys['signer'] = 'throw';
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runDeferredUpdates();
		$this->assertSame( 0, $this->getServiceContainer()->getJobQueueGroup()->get( PurgeActorJob::TYPE )
			->getSize() );
		$this->assertSame( 0, $fetches );
	}

	public function testSignedDeleteOfTheActorDropsItsFollows() {
		$this->setRemoteStatus( 200, $fetches );
		$feed = $this->newCategory();
		$other = $this->newOtherCategory();
		$this->getFollowers()->add( $feed, self::REMOTE, self::SHARED_INBOX );
		$this->getFollowers()->add( $other, self::REMOTE, self::SHARED_INBOX );
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurges();
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
		$this->assertSame( 0, $this->getFollowers()->count( $other ) );
		$this->assertSame( 0, $fetches, 'a verified Delete needs no fetch' );
	}

	public function testUnverifiedDeleteOfAGoneActorDropsItsFollows() {
		$this->setRemoteStatus( 410, $fetches );
		$feed = $this->newCategory();
		$this->getFollowers()->add( $feed, self::REMOTE, self::SHARED_INBOX );
		$this->keys['signer'] = null;
		$tombstone = [ 'type' => 'Delete', 'actor' => self::REMOTE,
			'object' => [ 'type' => 'Tombstone', 'id' => self::REMOTE ] ];
		$this->assertSame( 202, $this->post( $tombstone, $feed->getHandle() )->getStatusCode() );
		$this->runPurges();
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
		$this->assertSame( 1, $fetches );
	}

	public function testUnverifiedDeleteOfALiveActorKeepsItsFollows() {
		$this->setRemoteStatus( 200, $fetches );
		$feed = $this->newCategory();
		$this->getFollowers()->add( $feed, self::REMOTE, self::SHARED_INBOX );
		$this->keys['signer'] = null;
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurges();
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
		$this->assertSame( 1, $fetches );
	}

	public function testUnverifiedDeleteOfAnotherObjectIsRefused() {
		$feed = $this->newCategory();
		$this->getFollowers()->add( $feed, self::REMOTE, self::SHARED_INBOX );
		$this->keys['signer'] = null;
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE . '/statuses/1' ];
		$this->assertSame( 401, $this->post( $delete, null )->getStatusCode() );
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
	}

	public function testPurgeJobDropsEveryFollowOfTheActor() {
		$feed = $this->newCategory();
		$other = $this->newOtherCategory();
		$followers = $this->getFollowers();
		$followers->add( $feed, self::REMOTE, self::SHARED_INBOX );
		$followers->add( $other, self::REMOTE, self::SHARED_INBOX );
		$followers->add( $feed, 'https://remote.example/users/b', self::SHARED_INBOX );
		$job = $this->getServiceContainer()->getJobFactory()
			->newJob( PurgeActorJob::TYPE, [ 'actor' => self::REMOTE, 'check' => false ] );
		$this->assertTrue( $job->run() );
		$this->assertSame( 1, $followers->count( $feed ) );
		$this->assertSame( 0, $followers->count( $other ) );
		$this->assertFalse( $followers->isFollower( self::REMOTE ) );
	}

	public function testOtherActivitiesAreDropped() {
		$feed = $this->newCategory();
		$like = [ 'type' => 'Like', 'actor' => self::REMOTE, 'object' => 'https://fedi.example.org/actors/x/notes/1' ];
		$this->assertSame( 202, $this->post( $like, $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
	}

	/**
	 * A category feed with one recorded item, and the item's note id.
	 *
	 * @return array{0: Feed, 1: int, 2: string}
	 */
	private function newItemNote(): array {
		$feed = $this->newCategory();
		$page = $this->getExistingTestPage( 'Post' );
		$services = $this->getServiceContainer();
		$services->getService( 'FediFeeds.Items' )->add( $feed, $page->getId(), '20261019000000' );
		$noteId = $services->getService( 'FediFeeds.Notes' )->getNoteId(
			$feed, new Item( $services->getPageStore()->getPageById( $page->getId() ) ) );
		return [ $feed, $page->getId(), $noteId ];
	}

	private static function newReaction( string $type, mixed $object, string $actor = self::REMOTE ): array {
		return [
			'id' => "$actor#" . strtolower( $type ) . '/1',
			'type' => $type,
			'actor' => $actor,
			'object' => $object,
		];
	}

	private function countReactions( int $pageId ): array {
		return $this->getReactions()->countForPage( $pageId );
	}

	public function testLikeAndAnnounceAreRecorded() {
		[ $feed, $pageId, $noteId ] = $this->newItemNote();
		$this->assertSame( 202, $this->post( self::newReaction( 'Like', $noteId ), null )->getStatusCode() );
		// An Announce may embed the note rather than name it
		$announce = self::newReaction( 'Announce', [ 'id' => $noteId, 'type' => 'Note' ] );
		$this->assertSame( 202, $this->post( $announce, $feed->getHandle() )->getStatusCode() );
		$this->assertSame( [ 'like' => 1, 'announce' => 1, 'quote' => 0 ], $this->countReactions( $pageId ) );
		$this->newSelectQueryBuilder()
			->select( [ 'fr_actor', 'fr_activity' ] )
			->from( 'fedifeeds_reaction' )
			->orderBy( 'fr_activity' )
			->assertResultSet( [
				[ self::REMOTE, self::REMOTE . '#announce/1' ],
				[ self::REMOTE, self::REMOTE . '#like/1' ],
			] );
	}

	public function testEmojiReactionsCountAsLikes() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		// A Like with content, and an EmojiReact
		$this->post( self::newReaction( 'Like', $noteId ) + [ 'content' => '🎉' ], null );
		$this->keys['signer'] = 'https://other.example/users/b';
		$this->post( self::newReaction( 'EmojiReact', $noteId, 'https://other.example/users/b' )
			+ [ 'content' => '👍' ], null );
		$this->assertSame( [ 'like' => 2, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testDuplicatesCountOnce() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->post( self::newReaction( 'EmojiReact', $noteId ) + [ 'content' => '👍' ], null );
		$this->post( self::newReaction( 'Announce', $noteId ), null );
		$this->post( self::newReaction( 'Announce', $noteId ), null );
		$this->assertSame( [ 'like' => 1, 'announce' => 1, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testUndoRemovesTheReaction() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->post( self::newReaction( 'Announce', $noteId ), null );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newReaction( 'Like', $noteId ) ];
		$this->assertSame( 202, $this->post( $undo, null )->getStatusCode() );
		$this->assertSame( [ 'like' => 0, 'announce' => 1, 'quote' => 0 ], $this->countReactions( $pageId ) );
		// Named by its id only
		$undo['object'] = self::REMOTE . '#announce/1';
		$this->post( $undo, null );
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testUndoFallsBackToTheKindAndObject() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$like = self::newReaction( 'Like', $noteId );
		unset( $like['id'] );
		$this->post( $like, null );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE,
			'object' => [ 'id' => self::REMOTE . '#other', 'type' => 'Like', 'object' => $noteId ] ];
		$this->post( $undo, null );
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testUndoTouchesOnlyTheSignersReaction() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->keys['signer'] = 'https://other.example/users/b';
		$undo = [
			'type' => 'Undo',
			'actor' => 'https://other.example/users/b',
			'object' => self::newReaction( 'Like', $noteId ),
		];
		$this->post( $undo, null );
		$this->assertSame( [ 'like' => 1, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testReactionsToWhatIsNotOursAreDropped() {
		[ $feed, $pageId, $noteId ] = $this->newItemNote();
		$objects = [
			'https://remote.example/notes/1',
			// Our actor, but no item it recorded
			'https://fedi.example.org/actors/' . $feed->getHandle() . '/notes/' . ( $pageId + 1000 ),
			'https://fedi.example.org/actors/category_999999/notes/' . $pageId,
			$noteId . '/activity',
			null,
		];
		foreach ( $objects as $object ) {
			$this->assertSame( 202, $this->post( self::newReaction( 'Like', $object ), null )->getStatusCode() );
		}
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testReactionWithABadSignature() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->keys['signer'] = 'https://other.example/users/b';
		$this->assertSame( 401, $this->post( self::newReaction( 'Like', $noteId ), null )->getStatusCode() );
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	private function runPurgeJobs(): void {
		$this->runDeferredUpdates();
		$this->runJobs( [ 'minJobs' => 0 ], [ 'type' => PurgeActorJob::TYPE ] );
	}

	public function testDeleteOfAReactorPurgesItsReactions() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->post( self::newReaction( 'Like', $noteId, 'https://other.example/users/b' ), null );
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurgeJobs();
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testUnverifiedDeleteOfAReactorPurgesOnlyWhenTheActorIsGone() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		// The key went with the actor
		$this->keys['signer'] = null;
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];

		$this->installMockHttp( new Client( [ 'handler' => new MockHandler( [ new Response( 200, [], '{}' ) ] ) ] ) );
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurgeJobs();
		$this->assertSame( [ 'like' => 1, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );

		$this->installMockHttp( new Client( [ 'handler' => new MockHandler( [ new Response( 410 ) ] ) ] ) );
		$this->post( $delete, null );
		$this->runPurgeJobs();
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	private static function newActorDocument( string $name = 'A' ): array {
		return [
			'id' => self::REMOTE,
			'type' => 'Person',
			'preferredUsername' => 'a',
			'name' => $name,
			'url' => 'https://remote.example/@a',
			'inbox' => self::REMOTE . '/inbox',
		];
	}

	private function getCachedActor(): ?array {
		$row = $this->newSelectQueryBuilder()
			->select( [ 'fa_handle', 'fa_name', 'fa_url' ] )
			->from( 'fedifeeds_actor' )
			->where( [ 'fa_actor' => self::REMOTE ] )
			->fetchRow();
		return $row ? (array)$row : null;
	}

	private function countFetchJobs(): int {
		$this->runDeferredUpdates();
		return $this->getServiceContainer()->getJobQueueGroup()->get( FetchActorJob::TYPE )->getSize();
	}

	public function testReactionCachesTheActorFromTheDocumentItsKeyCameFrom() {
		[ , , $noteId ] = $this->newItemNote();
		$this->keys['fetched'] = self::newActorDocument();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->assertEquals( [ 'fa_handle' => 'a@remote.example', 'fa_name' => 'A',
			'fa_url' => 'https://remote.example/@a' ], $this->getCachedActor() );
		$this->assertSame( 0, $this->countFetchJobs() );
	}

	public function testReactionQueuesAFetchOfAnActorNotCached() {
		[ , , $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->assertNull( $this->getCachedActor() );
		$this->assertSame( 1, $this->countFetchJobs() );

		$this->keys['document'] = self::newActorDocument();
		$this->setService( 'FediFeeds.DocumentFetcher', $this->newDocumentFetcher() );
		$this->runJobs( [ 'minJobs' => 1 ], [ 'type' => FetchActorJob::TYPE ] );
		$this->assertEquals( [ 'fa_handle' => 'a@remote.example', 'fa_name' => 'A',
			'fa_url' => 'https://remote.example/@a' ], $this->getCachedActor() );
	}

	public function testReactionOfAFreshlyCachedActorFetchesNothing() {
		[ , , $noteId ] = $this->newItemNote();
		$this->getRemoteActors()->update( self::REMOTE, self::newActorDocument() );
		$this->post( self::newReaction( 'Announce', $noteId ), null );
		$this->assertSame( 0, $this->countFetchJobs() );
	}

	public function testUpdateRefreshesAKnownActor() {
		$this->getRemoteActors()->update( self::REMOTE, self::newActorDocument() );
		$update = [ 'type' => 'Update', 'actor' => self::REMOTE,
			'object' => self::newActorDocument( 'Renamed' ) ];
		$this->assertSame( 202, $this->post( $update, null )->getStatusCode() );
		$this->assertEquals( [ 'fa_handle' => 'a@remote.example', 'fa_name' => 'Renamed',
			'fa_url' => 'https://remote.example/@a' ], $this->getCachedActor() );

		// Another actor's document is not taken
		$update['object'] = [ 'id' => 'https://other.example/users/b' ] + self::newActorDocument();
		$this->post( $update, null );
		$this->assertSame( 'Renamed', $this->getCachedActor()['fa_name'] );
	}

	public function testUpdateOfAnUnknownActorIsDroppedUnverified() {
		$this->keys['signer'] = 'throw';
		$update = [ 'type' => 'Update', 'actor' => self::REMOTE, 'object' => self::newActorDocument() ];
		$this->assertSame( 202, $this->post( $update, null )->getStatusCode() );
		$this->assertNull( $this->getCachedActor() );
	}

	public function testDeleteOfAReactorPurgesTheCachedActor() {
		[ , , $noteId ] = $this->newItemNote();
		$this->keys['fetched'] = self::newActorDocument();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->assertNotNull( $this->getCachedActor() );
		$this->post( [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ], null );
		$this->runPurgeJobs();
		$this->assertNull( $this->getCachedActor() );
	}

	public function testDeleteOfSomethingElseKeepsTheReactions() {
		[ , $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE,
			'object' => [ 'id' => 'https://remote.example/notes/9', 'type' => 'Tombstone' ] ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurgeJobs();
		$this->assertSame( [ 'like' => 1, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}

	public function testFollowOfNoFeed() {
		$follow = [ 'type' => 'Follow', 'actor' => self::REMOTE, 'object' => 'https://fedi.example.org/actors/blog' ];
		$this->assertSame( 404, $this->post( $follow, null )->getStatusCode() );
	}

	public function testFollowersShowsOnlyTheCount() {
		$feed = $this->newCategory();
		$this->post( self::newFollow( $feed ), $feed->getHandle() );
		$services = $this->getServiceContainer();
		$response = $this->executeHandler(
			new FollowersHandler( $services->getService( 'FediFeeds.Notes' ),
				$services->getService( 'FediFeeds.FeedLookup' ), $this->getFollowers() ),
			new RequestData( [ 'pathParams' => [ 'handle' => $feed->getHandle() ] ] )
		);
		$this->assertSame( [
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id' => 'https://fedi.example.org/actors/' . $feed->getHandle() . '/followers',
			'type' => 'OrderedCollection',
			'totalItems' => 1,
		], json_decode( $response->getBody(), true ) );
	}

	/** Saves a page in the feed's category and returns its note id. */
	private function newNote( Feed $feed ): string {
		$this->editPage( 'First post', "Hello.\n\n[[Category:Posts]]" );
		$this->runDeferredUpdates();
		$post = $this->getServiceContainer()->getPageStore()->getPageByText( 'First post' )->getId();
		return 'https://fedi.example.org/actors/' . $feed->getHandle() . "/notes/$post";
	}

	private static function newQuoteRequest( string $note ): array {
		return [
			'@context' => [ 'https://www.w3.org/ns/activitystreams',
				[ 'QuoteRequest' => 'https://w3id.org/fep/044f#QuoteRequest' ] ],
			'id' => self::REQUEST,
			'type' => 'QuoteRequest',
			'actor' => self::REMOTE,
			'object' => $note,
			'instrument' => [
				'id' => self::POST,
				'type' => 'Note',
				'attributedTo' => self::REMOTE,
				'quote' => $note,
			],
		];
	}

	/** @return array[] The params of the queued deliveries */
	private function getDeliveries(): array {
		$this->runDeferredUpdates();
		$params = [];
		foreach ( $this->getServiceContainer()->getJobQueueGroup()->get( DeliveryJob::TYPE )->getAllQueuedJobs()
			as $job
		) {
			$params[] = $job->getParams();
		}
		return $params;
	}

	/** @return array|int The authorization at the URL, or the HTTP error's code */
	private function getQuoteAuthorization( string $url ) {
		$this->assertSame( 1, preg_match( '#^https://fedi\.example\.org/actors/(.+)/quote_authorizations/(\d+)$#',
			$url, $m ) );
		$services = $this->getServiceContainer();
		$handler = new QuoteAuthorizationHandler( $services->getService( 'FediFeeds.Notes' ),
			$services->getService( 'FediFeeds.FeedLookup' ), $this->getQuotes() );
		$request = new RequestData( [ 'pathParams' => [ 'handle' => $m[1], 'id' => $m[2] ] ] );
		try {
			$response = $this->executeHandler( $handler, $request );
		} catch ( LocalizedHttpException $ex ) {
			return $ex->getCode();
		}
		$this->assertSame( 'application/activity+json', $response->getHeaderLine( 'Content-Type' ) );
		return json_decode( $response->getBody(), true );
	}

	/** How many quotes the notes of 'First post' got, as action=info counts them */
	private function countQuotes(): int {
		$page = $this->getServiceContainer()->getPageStore()->getPageByText( 'First post' )->getId();
		return $this->countReactions( $page )['quote'];
	}

	/** Quotes a note and returns the note and the URL of its authorization. */
	private function quote( Feed $feed ): array {
		$note = $this->newNote( $feed );
		$this->assertSame( 202, $this->post( self::newQuoteRequest( $note ), null )->getStatusCode() );
		$deliveries = $this->getDeliveries();
		$this->assertCount( 1, $deliveries );
		return [ $note, $deliveries[0]['activity']['result'] ];
	}

	public function testQuoteRequestIsAcceptedWithAnAuthorization() {
		$feed = $this->newCategory();
		[ $note, $url ] = $this->quote( $feed );
		$actor = 'https://fedi.example.org/actors/' . $feed->getHandle();

		$delivery = $this->getDeliveries()[0];
		$this->assertSame( self::SHARED_INBOX, $delivery['inbox'] );
		$this->assertSame( "$actor#main-key", $delivery['keyId'] );
		$accept = $delivery['activity'];
		$this->assertSame( 'https://www.w3.org/ns/activitystreams', $accept['@context'][0] );
		$this->assertSame( 'https://w3id.org/fep/044f#QuoteAuthorization',
			$accept['@context'][1]['QuoteAuthorization'] );
		$this->assertSame( 'Accept', $accept['type'] );
		$this->assertSame( $actor, $accept['actor'] );
		$this->assertSame( [
			'id' => self::REQUEST,
			'type' => 'QuoteRequest',
			'actor' => self::REMOTE,
			'object' => $note,
			'instrument' => self::POST,
		], $accept['object'] );
		$this->assertStringStartsWith( "$actor/quote_authorizations/", $accept['result'] );

		$authorization = $this->getQuoteAuthorization( $url );
		$this->assertSame( $accept['@context'], $authorization['@context'] );
		unset( $authorization['@context'] );
		$this->assertSame( [
			'id' => $url,
			'type' => 'QuoteAuthorization',
			'attributedTo' => $actor,
			'interactingObject' => self::POST,
			'interactionTarget' => $note,
		], $authorization );
	}

	public function testSectionNoteIsQuotedUntilTheSectionGoes() {
		$text = "{{FEDIFEEDSNAME:Releases|section}}\n";
		$this->editPage( 'Release notes', $text );
		$this->editPage( 'Release notes', "$text\n== 1.1 ==\nThe second release.\n" );
		$this->runDeferredUpdates();
		$page = $this->getServiceContainer()->getPageStore()->getPageByText( 'Release notes' )->getId();
		$note = "https://fedi.example.org/actors/section_$page/notes/MS4x";

		$this->assertSame( 202, $this->post( self::newQuoteRequest( $note ), null )->getStatusCode() );
		$url = $this->getDeliveries()[0]['activity']['result'];
		$this->assertSame( $note, $this->getQuoteAuthorization( $url )['interactionTarget'] );

		$this->editPage( 'Release notes', $text );
		$this->assertSame( 404, $this->getQuoteAuthorization( $url ) );
	}

	public function testFeedInboxTakesTheSameQuoteRequest() {
		$feed = $this->newCategory();
		$note = $this->newNote( $feed );
		$this->assertSame( 202, $this->post( self::newQuoteRequest( $note ), $feed->getHandle() )->getStatusCode() );
		$this->assertSame( '/actors/' . $feed->getHandle() . '/inbox', $this->keys['target'] );
		$this->assertCount( 1, $this->getDeliveries() );
		$this->assertTrue( $this->getQuotes()->isQuoter( self::REMOTE ) );
	}

	public function testRepeatedQuoteRequestKeepsTheAuthorization() {
		$feed = $this->newCategory();
		[ $note, $url ] = $this->quote( $feed );
		$again = [ 'id' => self::REQUEST . '-again' ] + self::newQuoteRequest( $note );
		$this->assertSame( 202, $this->post( $again, null )->getStatusCode() );
		$deliveries = $this->getDeliveries();
		$this->assertCount( 2, $deliveries );
		$this->assertSame( $url, $deliveries[1]['activity']['result'] );
		// The same post counts once
		$this->assertSame( 1, $this->countQuotes() );
	}

	public static function provideDroppedQuoteRequest(): iterable {
		yield 'a note that is not there' => [ static fn ( $note ) => [ 'object' => "{$note}0" ] ];
		yield 'another wiki\'s note' => [
			static fn ( $note ) => [ 'object' => str_replace( 'fedi.example.org', 'other.example', $note ) ],
		];
		yield 'a post on another server' => [
			static fn ( $note ) => [ 'instrument' => 'https://other.example/notes/1' ],
		];
		yield 'no post' => [ static fn ( $note ) => [ 'instrument' => null ] ];
		yield 'a post id too long to store' => [
			static fn ( $note ) => [ 'instrument' => self::POST . str_repeat( '1', 255 ) ],
		];
		yield 'a request id on another server' => [
			static fn ( $note ) => [ 'id' => 'https://other.example/quote_requests/1' ],
		];
	}

	/**
	 * @dataProvider provideDroppedQuoteRequest
	 */
	public function testDroppedQuoteRequest( callable $change ) {
		$feed = $this->newCategory();
		$note = $this->newNote( $feed );
		$request = $change( $note ) + self::newQuoteRequest( $note );
		$this->assertSame( 202, $this->post( $request, null )->getStatusCode() );
		$this->assertSame( [], $this->getDeliveries() );
		$this->assertFalse( $this->getQuotes()->isQuoter( self::REMOTE ) );
	}

	public function testQuoteRequestWithABadSignature() {
		$feed = $this->newCategory();
		$note = $this->newNote( $feed );
		$this->keys['signer'] = null;
		$this->assertSame( 401, $this->post( self::newQuoteRequest( $note ), null )->getStatusCode() );
		$this->keys['signer'] = 'https://other.example/users/b';
		$this->assertSame( 401, $this->post( self::newQuoteRequest( $note ), null )->getStatusCode() );
		$this->assertSame( [], $this->getDeliveries() );
		$this->assertFalse( $this->getQuotes()->isQuoter( self::REMOTE ) );
	}

	public static function provideWithdrawal(): iterable {
		yield 'Undo of the request' => [ static fn ( $note ) => [
			'type' => 'Undo',
			'actor' => self::REMOTE,
			'object' => self::newQuoteRequest( $note ),
		] ];
		yield 'Undo of the request by its id' => [ static fn () => [
			'type' => 'Undo',
			'actor' => self::REMOTE,
			'object' => self::REQUEST,
		] ];
		yield 'Delete of the post' => [ static fn () => [
			'type' => 'Delete',
			'actor' => self::REMOTE,
			'object' => [ 'id' => self::POST, 'type' => 'Tombstone' ],
		] ];
		yield 'Delete of the actor' => [ static fn () => [
			'type' => 'Delete',
			'actor' => self::REMOTE,
			'object' => self::REMOTE,
		] ];
	}

	/**
	 * @dataProvider provideWithdrawal
	 */
	public function testWithdrawalRemovesTheAuthorization( callable $withdrawal ) {
		$feed = $this->newCategory();
		[ $note, $url ] = $this->quote( $feed );
		$this->assertSame( 1, $this->countQuotes() );
		$this->assertSame( 202, $this->post( $withdrawal( $note ), null )->getStatusCode() );
		// A Delete of the actor is purged by a job
		$this->runPurges();
		$this->assertSame( 404, $this->getQuoteAuthorization( $url ) );
		$this->assertFalse( $this->getQuotes()->isQuoter( self::REMOTE ) );
		$this->assertSame( 0, $this->countQuotes() );
	}

	public function testWithdrawalByAnotherActorKeepsTheAuthorization() {
		$feed = $this->newCategory();
		[ , $url ] = $this->quote( $feed );
		$this->keys['signer'] = 'https://remote.example/users/b';
		$delete = [ 'type' => 'Delete', 'actor' => 'https://remote.example/users/b', 'object' => self::POST ];
		$undo = [ 'type' => 'Undo', 'actor' => 'https://remote.example/users/b', 'object' => self::REQUEST ];
		$this->assertSame( 202, $this->post( $undo, null )->getStatusCode() );
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->assertSame( $url, $this->getQuoteAuthorization( $url )['id'] );
		$this->assertSame( 1, $this->countQuotes() );
	}

	public function testDeleteFromAQuoterIsVerified() {
		$feed = $this->newCategory();
		[ , $url ] = $this->quote( $feed );
		$this->keys['signer'] = null;
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::POST ];
		$this->assertSame( 401, $this->post( $delete, null )->getStatusCode() );
		$this->assertSame( $url, $this->getQuoteAuthorization( $url )['id'] );
	}

	public function testUnverifiedDeleteOfAGoneQuoterRemovesTheAuthorization() {
		$feed = $this->newCategory();
		[ , $url ] = $this->quote( $feed );
		$this->setRemoteStatus( 404 );
		$this->keys['signer'] = null;
		$delete = [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ];
		$this->assertSame( 202, $this->post( $delete, null )->getStatusCode() );
		$this->runPurges();
		$this->assertSame( 404, $this->getQuoteAuthorization( $url ) );
	}

	public function testNoAuthorizationOnceTheNoteIsGone() {
		$feed = $this->newCategory();
		[ , $url ] = $this->quote( $feed );
		$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( $this->getServiceContainer()->getTitleFactory()->newFromText( 'First post' ) ) );
		$this->assertSame( 404, $this->getQuoteAuthorization( $url ) );
		$this->assertSame( 404, $this->getQuoteAuthorization( "{$url}0" ) );
	}

	private function turnInteractionsOff(): void {
		$this->overrideConfigValue( 'FediFeedsInteractions', false );
	}

	private function countRows( string $table ): int {
		return (int)$this->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $table )->fetchField();
	}

	public function testReactionsAreDroppedWhileInteractionsAreOff() {
		$this->turnInteractionsOff();
		[ $feed, $pageId, $noteId ] = $this->newItemNote();
		$this->keys['fetched'] = self::newActorDocument();
		$activities = [
			self::newReaction( 'Like', $noteId ),
			self::newReaction( 'Like', $noteId ) + [ 'content' => '🎉' ],
			self::newReaction( 'EmojiReact', $noteId ) + [ 'content' => '👍' ],
			self::newReaction( 'Announce', [ 'id' => $noteId, 'type' => 'Note' ] ),
		];
		foreach ( $activities as $activity ) {
			$this->assertSame( 202, $this->post( $activity, null )->getStatusCode() );
			$this->assertSame( 202, $this->post( $activity, $feed->getHandle() )->getStatusCode() );
		}
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
		$this->assertSame( 0, $this->countRows( 'fedifeeds_reaction' ) );
		$this->assertSame( 0, $this->countRows( 'fedifeeds_actor' ) );
		$this->assertSame( 0, $this->countFetchJobs() );
		$this->assertFalse( $this->getReactions()->isReactor( self::REMOTE ) );
	}

	public function testQuoteRequestIsRejectedWhileInteractionsAreOff() {
		$this->turnInteractionsOff();
		$feed = $this->newCategory();
		$note = $this->newNote( $feed );
		$this->assertSame( 202, $this->post( self::newQuoteRequest( $note ), null )->getStatusCode() );
		$this->assertFalse( $this->getQuotes()->isQuoter( self::REMOTE ) );
		$this->assertSame( 0, $this->countRows( 'fedifeeds_quote' ) );
		$this->assertSame( 0, $this->countRows( 'fedifeeds_reaction' ) );

		$deliveries = $this->getDeliveries();
		$this->assertCount( 1, $deliveries );
		$this->assertSame( self::SHARED_INBOX, $deliveries[0]['inbox'] );
		$actor = 'https://fedi.example.org/actors/' . $feed->getHandle();
		$reject = $deliveries[0]['activity'];
		$this->assertSame( 'Reject', $reject['type'] );
		$this->assertSame( $actor, $reject['actor'] );
		$this->assertStringStartsWith( "$actor#rejects/quote_requests/", $reject['id'] );
		$this->assertSame( [
			'id' => self::REQUEST,
			'type' => 'QuoteRequest',
			'actor' => self::REMOTE,
			'object' => $note,
			'instrument' => self::POST,
		], $reject['object'] );
		$this->assertArrayNotHasKey( 'result', $reject );
	}

	public function testDroppedQuoteRequestIsNotRejectedWhileInteractionsAreOff() {
		$this->turnInteractionsOff();
		$feed = $this->newCategory();
		$note = $this->newNote( $feed );
		$this->post( [ 'object' => "{$note}0" ] + self::newQuoteRequest( $note ), null );
		$this->assertSame( [], $this->getDeliveries() );
	}

	public function testFollowsWorkWhileInteractionsAreOff() {
		$this->turnInteractionsOff();
		$feed = $this->newCategory();
		$this->assertSame( 202, $this->post( self::newFollow( $feed ), $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 1, $this->getFollowers()->count( $feed ) );
		$deliveries = $this->getDeliveries();
		$this->assertCount( 1, $deliveries );
		$this->assertSame( 'Accept', $deliveries[0]['activity']['type'] );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newFollow( $feed ) ];
		$this->assertSame( 202, $this->post( $undo, $feed->getHandle() )->getStatusCode() );
		$this->assertSame( 0, $this->getFollowers()->count( $feed ) );
	}

	public function testWithdrawalsStillPurgeWhileInteractionsAreOff() {
		[ $feed, $pageId, $noteId ] = $this->newItemNote();
		$this->post( self::newReaction( 'Like', $noteId ), null );
		$this->post( self::newReaction( 'Announce', $noteId ), null );
		[ $note, $url ] = $this->quote( $feed );
		$this->assertSame( [ 'like' => 1, 'announce' => 1, 'quote' => 0 ], $this->countReactions( $pageId ) );
		$this->assertSame( 1, $this->countQuotes() );

		$this->turnInteractionsOff();
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newReaction( 'Like', $noteId ) ];
		$this->assertSame( 202, $this->post( $undo, null )->getStatusCode() );
		$this->assertSame( [ 'like' => 0, 'announce' => 1, 'quote' => 0 ], $this->countReactions( $pageId ) );
		$undo = [ 'type' => 'Undo', 'actor' => self::REMOTE, 'object' => self::newQuoteRequest( $note ) ];
		$this->assertSame( 202, $this->post( $undo, null )->getStatusCode() );
		$this->assertSame( 404, $this->getQuoteAuthorization( $url ) );
		$this->assertSame( 0, $this->countQuotes() );

		// A Delete of the actor purges the rest
		$this->post( [ 'type' => 'Delete', 'actor' => self::REMOTE, 'object' => self::REMOTE ], null );
		$this->runPurgeJobs();
		$this->assertSame( [ 'like' => 0, 'announce' => 0, 'quote' => 0 ], $this->countReactions( $pageId ) );
	}
}

<?php

namespace MediaWiki\Extension\FediFeeds;

use MediaWiki\Extension\FediFeeds\Signatures\GoneActors;
use MediaWiki\Extension\FediFeeds\Signatures\RemoteKeys;
use MediaWiki\Extension\FediFeeds\Signatures\SignedFetch;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;

/**
 * Drops what a remote actor that deleted itself left here: its follows of every feed, its
 * quote authorizations, its Likes and Announces, what is cached about it and its cached key
 */
class PurgeActorJob extends Job {

	public const TYPE = 'fedifeedsPurgeActor';

	/**
	 * @param array $params actor (string); check (bool), true when the Delete's signature did
	 *  not verify, so the actor has to be seen gone first; keyId (string, optional), the key
	 *  to forget
	 */
	public function __construct(
		array $params,
		private readonly SignedFetch $signedFetch,
		private readonly Followers $followers,
		private readonly Quotes $quotes,
		private readonly Reactions $reactions,
		private readonly RemoteActors $remoteActors,
		private readonly RemoteKeys $remoteKeys
	) {
		parent::__construct( self::TYPE, $params );
		$this->removeDuplicates = true;
	}

	/**
	 * @param array $params As for the constructor
	 */
	public static function newSpec( array $params ): JobSpecification {
		return new JobSpecification( self::TYPE, $params, [ 'removeDuplicates' => true ] );
	}

	public function run(): bool {
		$actor = (string)$this->params['actor'];
		if ( ( $this->params['check'] ?? true ) && !GoneActors::isGone( $this->signedFetch, $actor ) ) {
			return true;
		}
		$this->followers->removeActor( $actor );
		$this->quotes->removeByActor( $actor );
		$this->reactions->removeActor( $actor );
		$this->remoteActors->remove( $actor );
		$this->remoteKeys->forget( (string)( $this->params['keyId'] ?? "$actor#main-key" ) );
		return true;
	}
}

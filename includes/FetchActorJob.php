<?php

namespace MediaWiki\Extension\FediFeeds;

use MediaWiki\Extension\FediFeeds\Signatures\RemoteKeys;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;

/**
 * Reads a remote actor that liked or shared a note into the cache of RemoteActors, outside the
 * request that brought its reaction
 */
class FetchActorJob extends Job {

	public const TYPE = 'fedifeedsFetchActor';

	/**
	 * @param array $params actor (string)
	 */
	public function __construct(
		array $params,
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
		// An actor whose reactions were undone or purged meanwhile is not kept
		if ( !$this->reactions->isReactor( $actor ) || !$this->remoteActors->isStale( $actor ) ) {
			return true;
		}
		$this->remoteActors->update( $actor, $this->remoteKeys->fetchDocument( $actor ) );
		return true;
	}
}

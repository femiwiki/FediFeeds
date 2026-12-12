<?php

namespace MediaWiki\Extension\FediFeeds;

use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;
use RuntimeException;

/**
 * Sends a feed's Follow of an account in $wgFediFeedsAutoFollow, unless it was sent before
 */
class FollowJob extends Job {

	public const TYPE = 'fedifeedsFollow';

	/**
	 * @param array $params feed (handle), account (user@host or actor id)
	 */
	public function __construct(
		array $params,
		private readonly Following $following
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
		$handle = (string)$this->params['feed'];
		$account = (string)$this->params['account'];
		if ( $this->following->has( $handle, $account ) ) {
			return true;
		}
		try {
			$this->following->send( $handle, $account );
		} catch ( RuntimeException $e ) {
			$this->setLastError( $e->getMessage() );
			return false;
		}
		return true;
	}
}

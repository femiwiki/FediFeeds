<?php

namespace MediaWiki\Extension\FediFeeds\Signatures;

use Femiwiki\ActivityPubKeys\DocumentFetcher;

/**
 * Tells whether a remote actor is gone, for a Delete whose signature cannot be checked because
 * the actor's key went with it
 */
class GoneActors {

	/**
	 * Whether the actor's document answers 404 or 410 to a signed GET. Anything else, a failure
	 * to connect included, is not taken to mean gone.
	 */
	public static function isGone( DocumentFetcher $documentFetcher, string $actor ): bool {
		return in_array( $documentFetcher->getStatus( $actor ), [ 404, 410 ], true );
	}
}

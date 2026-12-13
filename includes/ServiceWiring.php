<?php

use Femiwiki\ActivityPubKeys\DocumentFetcher;
use Femiwiki\ActivityPubKeys\RemoteKeys;
use Femiwiki\ActivityPubKeys\Verifier;
use GuzzleHttp\Psr7\HttpFactory;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\FediFeeds\Actors;
use MediaWiki\Extension\FediFeeds\FeedLookup;
use MediaWiki\Extension\FediFeeds\Followers;
use MediaWiki\Extension\FediFeeds\Following;
use MediaWiki\Extension\FediFeeds\Items;
use MediaWiki\Extension\FediFeeds\Notes;
use MediaWiki\Extension\FediFeeds\Quotes;
use MediaWiki\Extension\FediFeeds\Reactions;
use MediaWiki\Extension\FediFeeds\RemoteActors;
use MediaWiki\Extension\FediFeeds\Signatures\LocalKeyStore;
use MediaWiki\Extension\FediFeeds\Signatures\WANCacheAdapter;
use MediaWiki\Extension\FediFeeds\Translations;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use Psr\Http\Message\RequestInterface;

/** @phpcs-require-sorted-array */
return [
	'FediFeeds.DocumentFetcher' => static function ( MediaWikiServices $services ): DocumentFetcher {
		$actors = new Actors( $services->getMainConfig(), $services->getTitleFormatter(),
			RequestContext::getMain(), $services->getPageProps(), $services->getRepoGroup(),
			$services->getLanguageNameUtils() );
		$keyId = $actors->getInstanceKeyId();
		$localKeyStore = $services->getService( 'FediFeeds.LocalKeyStore' );
		// Signed as the instance actor, since a server in Mastodon's secure mode refuses unsigned
		// fetches; the remote may fetch the instance actor to check it, which it serves unsigned
		return new DocumentFetcher(
			$services->getHttpRequestFactory()->createGuzzleClient( [ 'timeout' => 5 ] ),
			new HttpFactory(),
			static fn ( RequestInterface $request ): RequestInterface =>
				$localKeyStore->getKey()->signRequest( $request, $keyId )
		);
	},
	'FediFeeds.FeedLookup' => static function ( MediaWikiServices $services ): FeedLookup {
		return new FeedLookup( $services->getPageStore(), $services->getLanguageNameUtils() );
	},
	'FediFeeds.Followers' => static function ( MediaWikiServices $services ): Followers {
		return new Followers( $services->getConnectionProvider() );
	},
	'FediFeeds.Following' => static function ( MediaWikiServices $services ): Following {
		return new Following(
			$services->getConnectionProvider(),
			$services->getHttpRequestFactory(),
			$services->getService( 'FediFeeds.DocumentFetcher' ),
			$services->getService( 'FediFeeds.Notes' )->actors,
			$services->getJobFactory(),
			(array)$services->getMainConfig()->get( 'FediFeedsAutoFollow' ),
		);
	},
	'FediFeeds.Items' => static function ( MediaWikiServices $services ): Items {
		return new Items( $services->getConnectionProvider() );
	},
	'FediFeeds.LocalKeyStore' => static function ( MediaWikiServices $services ): LocalKeyStore {
		return new LocalKeyStore( $services->getConnectionProvider() );
	},
	'FediFeeds.Notes' => static function ( MediaWikiServices $services ): Notes {
		return new Notes(
			new Actors( $services->getMainConfig(), $services->getTitleFormatter(),
				RequestContext::getMain(), $services->getPageProps(), $services->getRepoGroup(),
				$services->getLanguageNameUtils() ),
			$services->getService( 'FediFeeds.Items' ),
			$services->getService( 'FediFeeds.FeedLookup' ),
			$services->getPageStore(),
			$services->getPageProps(),
			$services->getRevisionLookup(),
			$services->getParserOutputAccess(),
			$services->getTitleFormatter(),
			(bool)$services->getMainConfig()->get( 'FediFeedsInteractions' ),
		);
	},
	'FediFeeds.Quotes' => static function ( MediaWikiServices $services ): Quotes {
		return new Quotes( $services->getConnectionProvider() );
	},
	'FediFeeds.Reactions' => static function ( MediaWikiServices $services ): Reactions {
		return new Reactions( $services->getConnectionProvider() );
	},
	'FediFeeds.RemoteActors' => static function ( MediaWikiServices $services ): RemoteActors {
		return new RemoteActors( $services->getConnectionProvider() );
	},
	'FediFeeds.RemoteKeys' => static function ( MediaWikiServices $services ): RemoteKeys {
		return new RemoteKeys(
			$services->getService( 'FediFeeds.DocumentFetcher' ),
			new WANCacheAdapter( $services->getWANObjectCache() )
		);
	},
	'FediFeeds.Translations' => static function ( MediaWikiServices $services ): Translations {
		return new Translations( ExtensionRegistry::getInstance()->isLoaded( 'Translate' ) );
	},
	'FediFeeds.Verifier' => static function ( MediaWikiServices $services ): Verifier {
		return new Verifier( $services->getService( 'FediFeeds.RemoteKeys' ) );
	},
];

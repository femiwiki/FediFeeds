<?php

namespace MediaWiki\Extension\FediFeeds\Tests;

use DateInterval;
use MediaWiki\Extension\FediFeeds\Signatures\WANCacheAdapter;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @covers \MediaWiki\Extension\FediFeeds\Signatures\WANCacheAdapter
 */
class WANCacheAdapterTest extends MediaWikiUnitTestCase {

	private function newCache(): WANCacheAdapter {
		return new WANCacheAdapter( new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );
	}

	public function testGetAndSet() {
		$cache = $this->newCache();
		$this->assertSame( 'default', $cache->get( 'a', 'default' ) );
		$this->assertFalse( $cache->has( 'a' ) );
		$this->assertTrue( $cache->set( 'a', [ 'pem' => 'PEM' ], 60 ) );
		$this->assertSame( [ 'pem' => 'PEM' ], $cache->get( 'a' ) );
		$this->assertTrue( $cache->has( 'a' ) );
		$this->assertTrue( $cache->set( 'b', [], new DateInterval( 'PT5M' ) ) );
		$this->assertSame( [], $cache->get( 'b', 'default' ) );
		$this->assertSame( [ 'a' => [ 'pem' => 'PEM' ], 'c' => null ], $cache->getMultiple( [ 'a', 'c' ] ) );
	}

	public function testSetWithoutTimeLeftDeletes() {
		$cache = $this->newCache();
		$cache->set( 'a', 1 );
		$cache->set( 'a', 2, 0 );
		$this->assertNull( $cache->get( 'a' ) );
	}

	public function testDelete() {
		$cache = $this->newCache();
		$cache->setMultiple( [ 'a' => 1, 'b' => 2 ] );
		$this->assertTrue( $cache->delete( 'a' ) );
		$this->assertNull( $cache->get( 'a' ) );
		$this->assertTrue( $cache->deleteMultiple( [ 'b' ] ) );
		$this->assertNull( $cache->get( 'b' ) );
		$this->assertFalse( $cache->clear(), 'WANObjectCache cannot clear itself' );
	}
}

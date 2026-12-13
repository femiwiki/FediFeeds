<?php

namespace MediaWiki\Extension\FediFeeds\Signatures;

use DateInterval;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * A PSR-16 cache in WANObjectCache's global keys, for http-signatures. WANObjectCache cannot
 * store false, so a value of false reads back as missing, and it cannot clear itself.
 */
class WANCacheAdapter implements CacheInterface {

	public function __construct(
		private readonly WANObjectCache $cache,
	) {
	}

	/** @inheritDoc */
	public function get( string $key, mixed $default = null ): mixed {
		$value = $this->cache->get( $this->makeKey( $key ) );
		return $value === false ? $default : $value;
	}

	/** @inheritDoc */
	// phpcs:ignore MediaWiki.Usage.NullableType.ExplicitNullableTypes -- a union with null already
	public function set( string $key, mixed $value, DateInterval|int|null $ttl = null ): bool {
		$seconds = self::toSeconds( $ttl );
		if ( $seconds !== null && $seconds <= 0 ) {
			return $this->delete( $key );
		}
		return $this->cache->set( $this->makeKey( $key ), $value, $seconds ?? WANObjectCache::TTL_INDEFINITE );
	}

	/** @inheritDoc */
	public function delete( string $key ): bool {
		return $this->cache->delete( $this->makeKey( $key ) );
	}

	/** @inheritDoc */
	public function clear(): bool {
		return false;
	}

	/** @inheritDoc */
	public function getMultiple( iterable $keys, mixed $default = null ): iterable {
		$values = [];
		foreach ( $keys as $key ) {
			$values[$key] = $this->get( $key, $default );
		}
		return $values;
	}

	/** @inheritDoc */
	// phpcs:ignore MediaWiki.Usage.NullableType.ExplicitNullableTypes -- a union with null already
	public function setMultiple( iterable $values, DateInterval|int|null $ttl = null ): bool {
		$ok = true;
		foreach ( $values as $key => $value ) {
			$ok = $this->set( $key, $value, $ttl ) && $ok;
		}
		return $ok;
	}

	/** @inheritDoc */
	public function deleteMultiple( iterable $keys ): bool {
		$ok = true;
		foreach ( $keys as $key ) {
			$ok = $this->delete( $key ) && $ok;
		}
		return $ok;
	}

	/** @inheritDoc */
	public function has( string $key ): bool {
		return $this->cache->get( $this->makeKey( $key ) ) !== false;
	}

	private function makeKey( string $key ): string {
		return $this->cache->makeGlobalKey( 'fedifeeds', $key );
	}

	private static function toSeconds( DateInterval|int|null $ttl ): ?int {
		if ( $ttl instanceof DateInterval ) {
			$now = new DateTimeImmutable();
			return $now->add( $ttl )->getTimestamp() - $now->getTimestamp();
		}
		return $ttl;
	}
}

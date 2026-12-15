<?php

declare(strict_types=1);

namespace Trix\WorldEdit\engine;

use Trix\WorldEdit\geometry\Region;

/** The chunks a job needs loaded, populated and retained before it may touch any block. */
final readonly class ChunkPlan{
	/**
	 * @param list<int> $keys packed chunk coordinates, see key()
	 * @param bool $generate whether missing chunks may be generated; read-only jobs and undo never generate
	 */
	private function __construct(public array $keys, public bool $generate){}

	public static function key(int $chunkX, int $chunkZ) : int{
		return ($chunkX << 32) | ($chunkZ & 0xFFFFFFFF);
	}

	public static function x(int $key) : int{
		return $key >> 32;
	}

	public static function z(int $key) : int{
		return ($key << 32) >> 32;
	}

	/** Chunk columns a region covers, without allocating them. */
	public static function columns(Region $region) : int{
		return (($region->maxX >> 4) - ($region->minX >> 4) + 1) * (($region->maxZ >> 4) - ($region->minZ >> 4) + 1);
	}

	public static function region(Region $region, bool $generate, int $maxChunks) : self{
		self::guard(self::columns($region), $maxChunks);
		$keys = [];
		for($x = $region->minX >> 4; $x <= $region->maxX >> 4; ++$x){
			for($z = $region->minZ >> 4; $z <= $region->maxZ >> 4; ++$z){
				$keys[] = self::key($x, $z);
			}
		}
		return new self($keys, $generate);
	}

	/** @param array<int, true> $keys chunk keys as array keys, as ChangeSet records them */
	public static function keys(array $keys, bool $generate, int $maxChunks) : self{
		self::guard(count($keys), $maxChunks);
		return new self(array_keys($keys), $generate);
	}

	public function count() : int{
		return count($this->keys);
	}

	private static function guard(int $chunks, int $maxChunks) : void{
		if($chunks > $maxChunks){
			throw new \InvalidArgumentException("Operation touches $chunks chunks; the limit is $maxChunks (chunks.max-chunks)");
		}
	}
}

<?php

declare(strict_types=1);

namespace Trix\WorldEdit\engine;

interface WorldAccess{
	public function id() : string;

	public function isValid() : bool;

	public function minY() : int;

	public function maxY() : int;

	/** Whether the chunk is loaded and populated, answered without any I/O. */
	public function isReady(int $chunkX, int $chunkZ) : bool;

	/**
	 * Retains the chunk until releaseChunks() and works towards making it editable: loads it when $load is set and
	 * generates or populates it when $generate is set. Returns true once it is loaded and populated, false while
	 * generation is still running; call again to poll. Throws when it can never become ready.
	 * A call on an unloaded chunk may read the disk, so callers budget those.
	 */
	public function prepare(int $chunkX, int $chunkZ, bool $load, bool $generate) : bool;

	/** Releases every chunk prepare() retained and abandons generation that has not started. */
	public function releaseChunks() : void;

	/** Pins one chunk for reads and writes until release() or another acquire(). */
	public function acquire(int $chunkX, int $chunkZ) : void;

	public function release() : void;

	/** Primary-layer state only, without the block entity checks read() makes; for inspection, never as an expected value. */
	public function stateAt(int $x, int $y, int $z) : int;

	public function read(int $x, int $y, int $z) : BlockValue;

	/**
	 * Replaces the block only while it still equals $expected.
	 * Returns the value actually stored, or null when the block changed since it was read.
	 */
	public function write(int $x, int $y, int $z, BlockValue $expected, BlockValue $value) : ?BlockValue;
}

<?php

declare(strict_types=1);

namespace Trix\WorldEdit\tests;

use Trix\WorldEdit\engine\BlockValue;
use Trix\WorldEdit\engine\ChunkPlan;
use Trix\WorldEdit\engine\WorldAccess;

final class MemoryWorld implements WorldAccess{
	/** @var array<string, BlockValue> */
	public array $blocks = [];
	public bool $valid = true;
	public bool $fail = false;
	public int $pins = 0;
	public bool $failRelease = false;
	public int $writes = 0;
	/** @var (\Closure() : void)|null */
	public ?\Closure $afterWrite = null;

	/**
	 * Chunks that are not ready, by ChunkPlan key: 'cold' loads in one call, 'missing' generates over $generationPolls polls.
	 * Every other chunk is loaded and populated.
	 * @var array<int, 'cold'|'missing'>
	 */
	public array $chunks = [];
	/** Polls a missing chunk needs after generation starts. */
	public int $generationPolls = 3;
	/** @var array<int, int> chunk key => polls left while generating */
	public array $generating = [];
	/** @var array<int, true> */
	public array $retained = [];
	/** @var array<int, string> chunk key => failure raised when its generation finishes */
	public array $generationFailures = [];
	public int $loads = 0;
	public int $generations = 0;
	public int $peakGenerating = 0;
	public int $peakRetained = 0;
	public int $releases = 0;
	/** @var array<int, true> chunks whose blocks were written, to prove nothing is written before preparation ends */
	public array $touched = [];
	/** @var (\Closure(int, int) : void)|null runs when a chunk is prepared, to simulate other activity */
	public ?\Closure $onPrepare = null;

	public function __construct(private string $name = 'test'){}

	public function isReady(int $chunkX, int $chunkZ) : bool{
		return !isset($this->chunks[ChunkPlan::key($chunkX, $chunkZ)]);
	}

	public function prepare(int $chunkX, int $chunkZ, bool $load, bool $generate) : bool{
		if(!$this->valid){
			throw new \RuntimeException('World is no longer loaded');
		}
		$key = ChunkPlan::key($chunkX, $chunkZ);
		$this->retained[$key] = true;
		$this->peakRetained = max($this->peakRetained, count($this->retained));
		($this->onPrepare)?->__invoke($chunkX, $chunkZ);
		$state = $this->chunks[$key] ?? null;
		if($state === null){
			return true;
		}
		if(!$load){
			throw new \RuntimeException("Chunk $chunkX,$chunkZ is not loaded");
		}
		if($state === 'cold'){
			++$this->loads;
			unset($this->chunks[$key]);
			return true;
		}
		if(!$generate){
			throw new \RuntimeException("Chunk $chunkX,$chunkZ is not generated");
		}
		if(!isset($this->generating[$key])){
			++$this->generations;
			$this->generating[$key] = $this->generationPolls;
			$this->peakGenerating = max($this->peakGenerating, count($this->generating));
			return false;
		}
		if(--$this->generating[$key] > 0){
			return false;
		}
		unset($this->generating[$key]);
		if(isset($this->generationFailures[$key])){
			throw new \RuntimeException($this->generationFailures[$key]);
		}
		unset($this->chunks[$key]);
		return true;
	}

	public function releaseChunks() : void{
		++$this->releases;
		$this->retained = [];
		$this->generating = [];
	}

	public function id() : string{ return $this->name; }

	public function isValid() : bool{ return $this->valid; }

	public function minY() : int{ return -64; }

	public function maxY() : int{ return 320; }

	/** Requires reads and writes to target the acquired chunk, like QuarkWorld. */
	public bool $strict = false;
	/** @var array{int, int}|null */
	private ?array $acquired = null;

	public function acquire(int $chunkX, int $chunkZ) : void{
		$this->pins = 1;
		$this->acquired = [$chunkX, $chunkZ];
	}

	public function release() : void{
		$this->pins = 0;
		$this->acquired = null;
		if($this->failRelease){
			throw new \RuntimeException('Injected release failure');
		}
	}

	private function checkPinned(int $x, int $z) : void{
		$this->touched[ChunkPlan::key($x >> 4, $z >> 4)] = true;
		if(isset($this->chunks[ChunkPlan::key($x >> 4, $z >> 4)])){
			throw new \LogicException("Block $x,$z is in a chunk that is not ready");
		}
		if($this->strict && $this->acquired !== [$x >> 4, $z >> 4]){
			throw new \LogicException("Block $x,$z accessed without its chunk acquired");
		}
	}

	public function stateAt(int $x, int $y, int $z) : int{
		return $this->read($x, $y, $z)->state;
	}

	public function read(int $x, int $y, int $z) : BlockValue{
		$this->checkPinned($x, $z);
		return $this->blocks["$x:$y:$z"] ?? BlockValue::of(0);
	}

	public function write(int $x, int $y, int $z, BlockValue $expected, BlockValue $value) : ?BlockValue{
		$this->checkPinned($x, $z);
		if($this->fail){
			throw new \RuntimeException('Injected write failure');
		}
		if(!$this->read($x, $y, $z)->equals($expected)){
			return null;
		}
		$this->set($x, $y, $z, $value);
		++$this->writes;
		($this->afterWrite)?->__invoke();
		return $value;
	}

	/** Changes a block outside any edit. */
	public function set(int $x, int $y, int $z, BlockValue $value) : void{
		$this->blocks["$x:$y:$z"] = $value;
	}
}

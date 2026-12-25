<?php

declare(strict_types=1);

namespace Trix\WorldEdit\quark;

use Trix\WorldEdit\Sessions;
use Trix\WorldEdit\geometry\Region;
use quark\color\Color;
use quark\math\Vector3;
use quark\player\Player;
use quark\scheduler\ClosureTask;
use quark\scheduler\TaskHandler;
use quark\scheduler\TaskScheduler;
use quark\world\particle\DustParticle;

/** Draws selection outlines, one viewer per run so a full cycle takes about a second. Idle with no viewers. */
final class Outlines{
	private const RANGE = 96;

	/** @var array<string, Player> */
	private array $viewers = [];
	/** @var TaskHandler<ClosureTask>|null */
	private ?TaskHandler $task = null;
	private bool $closed = false;

	public function __construct(private readonly TaskScheduler $scheduler, private readonly Sessions $sessions){}

	public function refresh(Player $player) : void{
		$owner = Sessions::owner($player);
		$session = $this->sessions->find($player);
		if(!$this->closed && $player->isConnected() && $session !== null && $session->outline && $session->first !== null && $session->second !== null &&
			$session->worldId === QuarkWorld::worldId($player->getWorld()) && $player->hasPermission('asyncworldedit.selection')){
			$this->viewers[$owner] = $player;
		}else{
			unset($this->viewers[$owner]);
		}
		$this->schedule();
	}

	public function refreshAll() : void{
		foreach($this->viewers as $player){
			$this->refresh($player);
		}
	}

	/** Teleport events fire before the move, so check the new world a tick later. */
	public function refreshLater(Player $player) : void{
		if(!$this->closed && ($this->sessions->find($player)->outline ?? false)){
			$this->scheduler->scheduleDelayedTask(new ClosureTask(function() use ($player) : void{ $this->refresh($player); }), 1);
		}
	}

	public function forget(Player $player) : void{
		unset($this->viewers[Sessions::owner($player)]);
		$this->schedule();
	}

	public function close() : void{
		$this->closed = true;
		$this->viewers = [];
		$this->schedule();
	}

	private function schedule() : void{
		$count = count($this->viewers);
		$period = $count === 0 ? 0 : max(1, (int) ceil(20 / $count));
		if($this->task !== null && $this->task->getPeriod() !== $period){
			$this->scheduler->cancelTask($this->task);
			$this->task = null;
		}
		if($period > 0 && $this->task === null){
			$this->task = $this->scheduler->scheduleDelayedRepeatingTask(new ClosureTask($this->draw(...)), $period, $period);
		}
	}

	private function draw() : void{
		$player = current($this->viewers);
		if($player === false){
			$player = reset($this->viewers);
			if($player === false){
				return;
			}
		}
		next($this->viewers);
		$this->refresh($player);
		$session = $this->sessions->find($player);
		if($session === null || !isset($this->viewers[Sessions::owner($player)])){
			return;
		}
		$region = $session->selection(QuarkWorld::worldId($player->getWorld()));
		$particle = new DustParticle(new Color(40, 220, 230));
		$position = $player->getPosition();
		foreach(self::points($region) as [$x, $y, $z]){
			if(($position->x - $x) ** 2 + ($position->y - $y) ** 2 + ($position->z - $z) ** 2 <= self::RANGE ** 2){
				$position->getWorld()->addParticle(new Vector3($x, $y, $z), $particle, [$player]);
			}
		}
	}

	/** @return \Generator<int, array{float, float, float}, void, void> */
	public static function points(Region $region) : \Generator{
		if($region->shape === 'cuboid'){
			$lo = [(float) $region->minX, (float) $region->minY, (float) $region->minZ];
			$hi = [$region->maxX + 1.0, $region->maxY + 1.0, $region->maxZ + 1.0];
			for($axis = 0; $axis < 3; ++$axis){
				$a = ($axis + 1) % 3;
				$b = ($axis + 2) % 3;
				$inset = $axis === 0 ? 0 : 1;
				for($edge = 0; $edge < 4; ++$edge){
					for($i = $inset; $i < 6 - $inset; ++$i){
						$point = $lo;
						$point[$a] = ($edge & 1) === 0 ? $lo[$a] : $hi[$a];
						$point[$b] = ($edge & 2) === 0 ? $lo[$b] : $hi[$b];
						$point[$axis] += ($hi[$axis] - $lo[$axis]) * $i / 5;
						yield $point;
					}
				}
			}
			return;
		}
		$min = [$region->minX, $region->minY, $region->minZ];
		$size = $region->size();
		$cylinder = $region->shape === 'cylinder';
		$rings = $cylinder ? min(3, $size[1]) : 3;
		for($ring = 0; $ring < $rings; ++$ring){
			$fixed = $cylinder ? 1 : $ring;
			$slice = $min[$fixed] + intdiv(($size[$fixed] - 1) * ($cylinder ? $ring : 1), $cylinder ? max(1, $rings - 1) : 2);
			foreach([($fixed + 1) % 3, ($fixed + 2) % 3] as $normal){
				$across = 3 - $fixed - $normal;
				$middle = intdiv($size[$normal] - 1, 2);
				$samples = min(6, $size[$across]);
				for($i = 0; $i < $samples; ++$i){
					$voxel = $min;
					$voxel[$fixed] = $slice;
					$voxel[$across] += intdiv((2 * $i + 1) * $size[$across], 2 * $samples);
					$voxel[$normal] += $middle;
					if(!$region->contains(...$voxel)){
						continue;
					}
					foreach([-1, 1] as $side){
						$inside = 0;
						$outside = ($side === -1 ? $middle : $size[$normal] - 1 - $middle) + 1;
						// Each line through the center has one contiguous run of selected blocks.
						while($outside - $inside > 1){
							$distance = intdiv($inside + $outside, 2);
							$voxel[$normal] = $min[$normal] + $middle + $distance * $side;
							if($region->contains(...$voxel)){
								$inside = $distance;
							}else{
								$outside = $distance;
							}
						}
						$point = [$voxel[0] + 0.5, $voxel[1] + 0.5, $voxel[2] + 0.5];
						$point[$normal] = (float) ($min[$normal] + $middle + $inside * $side + ($side === 1 ? 1 : 0));
						yield $point;
					}
				}
			}
		}
	}
}

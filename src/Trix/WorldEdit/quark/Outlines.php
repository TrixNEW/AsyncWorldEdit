<?php

declare(strict_types=1);

namespace Trix\WorldEdit\quark;

use Trix\WorldEdit\Session;
use Trix\WorldEdit\Sessions;
use Trix\WorldEdit\geometry\Region;
use pocketmine\network\mcpe\protocol\PrimitiveShapesPacket;
use pocketmine\network\mcpe\protocol\types\shape\PacketShapeData;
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
	// Shape IDs are local to each client. Reserve twelve consecutive IDs for AWE.
	private const EDGE_ID = 0x41574500;
	/** @var array<int, array{array{int,int,int}, array{int,int,int}, int}> Last accepted corners and dimension per connection. */
	private array $boxes = [];

	/** @var array<int, Player> */
	private array $viewers = [];
	/** @var TaskHandler<ClosureTask>|null */
	private ?TaskHandler $task = null;
	private bool $closed = false;

	public function __construct(private readonly TaskScheduler $scheduler, private readonly Sessions $sessions){}

	public function refresh(Player $player) : void{
		$this->sync($player);
	}

	private function visibleSelection(Player $player) : ?Session{
		$session = $this->sessions->find($player);
		return !$this->closed && $player->isConnected() && $session?->outline && $session->first !== null && $session->second !== null &&
			$session->worldId === QuarkWorld::worldId($player->getWorld()) && $player->hasPermission('asyncworldedit.selection') ? $session : null;
	}

	private function sync(Player $player) : ?Session{
		$owner = spl_object_id($player);
		$session = $this->visibleSelection($player);
		if($session !== null){
			if(!isset($this->viewers[$owner])){
				$this->viewers[$owner] = $player;
				$this->schedule();
			}
			if($session->shape !== 'cuboid'){
				$this->clearBox($player, $owner);
			}
			return $session;
		}
		if(isset($this->viewers[$owner]) && $this->clearBox($player, $owner)){
			unset($this->viewers[$owner]);
			$this->schedule();
		}
		return null;
	}

	public function refreshAll() : void{
		foreach($this->viewers as $player){
			$this->refresh($player);
		}
	}

	/** Teleport events fire before the move, so check the new world a tick later. */
	public function refreshLater(Player $player) : void{
		$session = $this->sessions->find($player);
		if(!$this->closed && $session?->outline && $session->first !== null && $session->second !== null){
			$this->scheduler->scheduleDelayedTask(new ClosureTask(function() use ($player) : void{
				if($player->isConnected()){
					$this->refresh($player);
				}
			}), 1);
		}
	}

	public function forget(Player $player) : void{
		$owner = spl_object_id($player);
		$this->clearBox($player, $owner);
		unset($this->viewers[$owner], $this->boxes[$owner]);
		$this->schedule();
	}

	public function close() : void{
		$this->closed = true;
		$viewers = $this->viewers;
		$this->viewers = [];
		$this->schedule();
		try{
			foreach($viewers as $owner => $player){
				$this->clearBox($player, $owner);
			}
		}finally{
			$this->boxes = [];
		}
	}

	private function clearBox(Player $player, int $owner) : bool{
		if(!isset($this->boxes[$owner])){
			return true;
		}
		$box = $this->boxes[$owner];
		unset($this->boxes[$owner]);
		if($player->isConnected()){
			$remove = [];
			for($i = 0; $i < 12; ++$i){
				$remove[] = PacketShapeData::remove(self::EDGE_ID + $i, $box[2]);
			}
			// A send hook can veto the removal. Keep the viewer scheduled to retry.
			if(!$player->getNetworkSession()->sendDataPacket(PrimitiveShapesPacket::create($remove)) && isset($this->viewers[$owner])){
				$this->boxes[$owner] = $box;
				return false;
			}
		}
		return true;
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
		$session = $this->sync($player);
		if($session === null || $session->first === null || $session->second === null){
			return;
		}
		if($session->shape === 'cuboid' && class_exists(PrimitiveShapesPacket::class) && method_exists($player->getNetworkSession(), 'sendDataPacketIf')){
			$owner = spl_object_id($player);
			$dimension = $player->getWorld()->getDimension()->networkId;
			$box = $this->boxes[$owner] ?? null;
			if($box !== null && $box[0] === $session->first && $box[1] === $session->second && $box[2] === $dimension){
				return;
			}
			$region = Region::between($session->first, $session->second);
			$box = [$session->first, $session->second, $dimension];
			$lines = [];
			$color = new Color(40, 220, 230);
			foreach(self::edges($region) as $i => [$start, $end]){
				$lines[] = PacketShapeData::line(self::EDGE_ID + $i, new Vector3(...$start), new Vector3(...$end), $color, $dimension);
			}
			// Packet hooks can clear or replace a selection before Quark queues the lines.
			if($player->getNetworkSession()->sendDataPacketIf(PrimitiveShapesPacket::create($lines), function() use ($owner, $player, $box) : bool{
				$current = $this->visibleSelection($player);
				return isset($this->viewers[$owner]) && $current?->shape === 'cuboid' && $current->first === $box[0] && $current->second === $box[1];
			})){
				$this->boxes[$owner] = $box;
			}
			return;
		}
		$region = Region::between($session->first, $session->second, $session->shape);
		$particle = new DustParticle(new Color(40, 220, 230));
		$position = $player->getPosition();
		foreach(self::points($region) as [$x, $y, $z]){
			if(($position->x - $x) ** 2 + ($position->y - $y) ** 2 + ($position->z - $z) ** 2 <= self::RANGE ** 2){
				$position->getWorld()->addParticle(new Vector3($x, $y, $z), $particle, [$player]);
			}
		}
	}

	/** @return \Generator<int, array{array{float,float,float}, array{float,float,float}, int}, void, void> */
	private static function edges(Region $region) : \Generator{
		$lo = [(float) $region->minX, (float) $region->minY, (float) $region->minZ];
		$hi = [$region->maxX + 1.0, $region->maxY + 1.0, $region->maxZ + 1.0];
		for($axis = 0; $axis < 3; ++$axis){
			$a = ($axis + 1) % 3;
			$b = ($axis + 2) % 3;
			for($edge = 0; $edge < 4; ++$edge){
				$start = $lo;
				$start[$a] = ($edge & 1) === 0 ? $lo[$a] : $hi[$a];
				$start[$b] = ($edge & 2) === 0 ? $lo[$b] : $hi[$b];
				$end = $start;
				$end[$axis] = $hi[$axis];
				yield [$start, $end, $axis];
			}
		}
	}

	/** @return \Generator<int, array{float, float, float}, void, void> */
	public static function points(Region $region) : \Generator{
		if($region->shape === 'cuboid'){
			foreach(self::edges($region) as [$start, $end, $axis]){
				$inset = $axis === 0 ? 0 : 1;
				for($i = $inset; $i < 6 - $inset; ++$i){
					$point = $start;
					$point[$axis] += ($end[$axis] - $start[$axis]) * $i / 5;
					yield [$point[0], $point[1], $point[2]];
				}
			}
			return;
		}
		$centerLines = [];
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
					// Only the shared center line can occur in two perpendicular slices.
					if(!$cylinder && $voxel[$across] === $min[$across] + intdiv($size[$across] - 1, 2)){
						if(isset($centerLines[$normal])){
							continue;
						}
						$centerLines[$normal] = true;
					}
					$voxel[$normal] += $middle;
					if(!$region->contains(...$voxel)){
						continue;
					}
					// The selected run is symmetric, so find its first voxel and mirror its outer face.
					$lo = 0;
					$hi = $middle;
					while($lo < $hi){
						$mid = intdiv($lo + $hi, 2);
						$voxel[$normal] = $min[$normal] + $mid;
						if($region->contains(...$voxel)){
							$hi = $mid;
						}else{
							$lo = $mid + 1;
						}
					}
					$point = [$voxel[0] + 0.5, $voxel[1] + 0.5, $voxel[2] + 0.5];
					$point[$normal] = (float) ($min[$normal] + $lo);
					yield $point;
					$point[$normal] = (float) ($min[$normal] + $size[$normal] - $lo);
					yield $point;
				}
			}
		}
	}
}

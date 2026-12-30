<?php

declare(strict_types=1);

namespace Trix\WorldEdit\tests;

use Trix\WorldEdit\Chat;
use Trix\WorldEdit\Main;
use Trix\WorldEdit\Edits;
use Trix\WorldEdit\Sessions;
use Trix\WorldEdit\Settings;
use Trix\WorldEdit\command\ClipboardCommands;
use Trix\WorldEdit\command\SelectionCommands;
use Trix\WorldEdit\engine\BlockValue;
use Trix\WorldEdit\engine\Editor;
use Trix\WorldEdit\geometry\Region;
use Trix\WorldEdit\quark\BlockStates;
use Trix\WorldEdit\quark\Outlines;
use Trix\WorldEdit\quark\QuarkWorld;
use Trix\WorldEdit\quark\Tools;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pocketmine\network\mcpe\protocol\PrimitiveShapesPacket;
use quark\network\mcpe\protocol\EncodedPacket;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use quark\player\Player;
use quark\block\Block;
use quark\block\VanillaBlocks;
use quark\event\block\BlockBreakEvent;
use quark\event\player\PlayerInteractEvent;
use quark\event\player\PlayerItemUseEvent;
use quark\inventory\SimpleInventory;
use quark\lang\Translatable;
use quark\math\Facing;
use quark\math\Vector3;
use quark\plugin\PluginBase;
use quark\scheduler\TaskScheduler;
use quark\utils\TextFormat as F;
use quark\world\World;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final class MainTest extends TestCase{
	protected function setUp() : void{
		if(!extension_loaded('pmmpthread') || !is_file(dirname(__DIR__, 2) . '/Quark/vendor/autoload.php')){
			self::markTestSkipped('Requires the Quark runtime and sibling source checkout');
		}
		require_once dirname(__DIR__, 2) . '/Quark/vendor/autoload.php';
		$loader = require dirname(__DIR__) . '/vendor/autoload.php';
		$loader->unregister();
		$loader->register(true);
		require_once __DIR__ . '/MemoryWorld.php';
	}

	public function testChatPreservesStateDetailsAndCleansUntrustedText() : void{
		self::assertSame('Oak Log [pillar_axis=x]', F::clean(Chat::block('minecraft:oak_log[pillar_axis=x]')));
		self::assertSame('custom:blue_ice', F::clean(Chat::block('custom:blue_ice')));
		self::assertSame('12,345', F::clean(Chat::value(12345)));
		self::assertSame(F::AQUA . 'one two' . F::GRAY, Chat::value("one\n" . F::RED . 'two'));
	}

	public function testMalformedWandMarkerIsIgnored() : void{
		$item = \quark\item\VanillaItems::WOODEN_AXE();
		$item->getNamedTag()->setString('asyncworldedit:wand', 'unexpected');
		self::assertFalse(Tools::isWand($item));
		$wand = Tools::wand();
		self::assertTrue(Tools::isWand($wand));
		self::assertSame('Selection Wand', F::clean($wand->getCustomName()));
		self::assertSame(['Left-click  Position 1', 'Right-click  Position 2'], array_map(F::clean(...), $wand->getLore()));
	}

	public function testWandCancelsBothEventsAndTargetingUsesTheSlabShape() : void{
		$world = new class extends World{
			public function __construct(){}
			public function getFolderName() : string{ return 'wand-test'; }
			public function isInWorld(int $x, int $y, int $z) : bool{ return true; }
			public function isChunkLoaded(int $x, int $z) : bool{ return $x === 0 && $z === 0; }
			public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
				$block = match([$x, $y, $z]){
					[1, 64, 0] => VanillaBlocks::OAK_SLAB(),
					[2, 64, 0], [4, 65, 0] => VanillaBlocks::STONE(),
					[3, 64, 0] => VanillaBlocks::OAK_FENCE(),
					default => VanillaBlocks::AIR()
				};
				$block->position($this, $x, $y, $z);
				return $block;
			}
		};
		(new ReflectionProperty(World::class, 'worldId'))->setValue($world, 1201);
		$player = new class($world) extends Player{
			public array $messages = [];
			public float $eyeY = 64.75;
			private UuidInterface $testUuid;
			private SimpleInventory $bag;
			public function __construct(private World $testWorld){
				$this->testUuid = Uuid::uuid4();
				$this->bag = new SimpleInventory(1);
			}
			public function getInventory() : SimpleInventory{ return $this->bag; }
			public function __destruct(){}
			public function getUniqueId() : UuidInterface{ return $this->testUuid; }
			public function getWorld() : World{ return $this->testWorld; }
			public function isConnected() : bool{ return true; }
			public function hasPermission(\quark\permission\Permission|string $name) : bool{ return true; }
			public function sendMessage(Translatable|string $message) : void{ $this->messages[] = $message; }
			public function getEyePos() : Vector3{ return new Vector3(0.5, $this->eyeY, 0.5); }
			public function getDirectionVector() : Vector3{ return new Vector3(1, 0, 0); }
		};
		$sessions = new Sessions(1048576);
		$settings = new Settings();
		$outlines = new Outlines(new TaskScheduler('Wand test'), $sessions);
		$plugin = (new ReflectionClass(Main::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty(Main::class, 'edits'))->setValue($plugin, new Edits(new Editor($settings), $sessions, new BlockStates(), $outlines));
		$tools = new Tools($plugin);
		$commands = new SelectionCommands($plugin->edits());
		$give = new ReflectionMethod($commands, 'wand');
		$give->invoke($commands, $player);
		$wand = $player->getInventory()->getItem(0);
		self::assertTrue(Tools::isWand($wand));
		try{
			$give->invoke($commands, $player);
			self::fail('Reported success with a full inventory');
		}catch(\RuntimeException $e){
			self::assertStringContainsString('Free an inventory slot', $e->getMessage());
		}
		self::assertCount(1, $player->messages);
		self::assertSame(1, $player->getInventory()->getItem(0)->getCount());
		$player->messages = [];
		$sessions->get($player)->brushItem = $wand->getTypeId();
		$use = new PlayerItemUseEvent($player, $wand, $player->getDirectionVector());
		$tools->onUse($use);
		self::assertFalse($use->isCancelled());
		$block = $world->getBlockAt(2, 64, 0);
		$click = new PlayerInteractEvent($player, $wand, $block, null, Facing::WEST, PlayerInteractEvent::LEFT_CLICK_BLOCK);
		$break = new BlockBreakEvent($player, $block, $wand, true);
		$tools->onInteract($click);
		$tools->onBreak($break);
		self::assertTrue($click->isCancelled());
		self::assertTrue($break->isCancelled());
		self::assertCount(1, $player->messages);
		$message = $player->messages[0];
		self::assertSame('[WE] Position 1: 2, 64, 0', F::clean($message));
		self::assertStringContainsString(F::AQUA . '2, 64, 0', $message);
		self::assertStringEndsWith(F::RESET, $message);
		$tools->onInteract(new PlayerInteractEvent($player, $wand, $block, null, Facing::WEST, PlayerInteractEvent::LEFT_CLICK_BLOCK));
		$tools->onBreak(new BlockBreakEvent($player, $block, $wand, true));
		self::assertSame([$message, $message], $player->messages);
		try{
			$plugin->edits()->select($player, 1, new Vector3(30000001, 64, 0));
			self::fail('Accepted a position outside the supported selection bounds');
		}catch(\InvalidArgumentException){
			self::assertSame([2, 64, 0], $sessions->get($player)->first);
		}
		self::assertSame(2, Tools::target($player, 5)?->getFloorX());
		self::assertNull(Tools::target($player, 1));
		$player->eyeY = 64.25;
		self::assertSame(1, Tools::target($player, 5)?->getFloorX());
		$player->eyeY = 65.25;
		$fence = Tools::target($player, 5);
		self::assertSame(3, $fence?->getFloorX());
		self::assertSame(64, $fence->getFloorY());
	}

	public function testSchematicAndEditorWorkShareOneOperationSlot() : void{
		$player = new class extends Player{
			/** @var list<string> */
			public array $messages = [];
			public function __construct(){ $this->uuid = Uuid::uuid4(); }
			public function __destruct(){}
			public function isConnected() : bool{ return true; }
			public function hasPermission(\quark\permission\Permission|string $name) : bool{ return false; }
			public function sendMessage(Translatable|string $message) : void{ $this->messages[] = F::clean($message); }
		};
		$sessions = new Sessions(1048576);
		$edits = new Edits(new Editor(new Settings()), $sessions, new BlockStates(), new Outlines(new TaskScheduler('Jobs'), $sessions));
		$session = $sessions->get($player);
		$session->file = (new \Vow\Deferred())->promise;
		$world = new MemoryWorld();
		$steps = (static function() : \Generator{
			yield null;
			return new \Trix\WorldEdit\schematic\SchematicData(1, 1, 1, pack('V', 0), ['minecraft:air']);
		})();
		try{
			$edits->submit($player, $world, $steps, 1, null);
			self::fail('Started a job during file transfer');
		}catch(\RuntimeException){
			self::assertNull($edits->editor->active(Sessions::owner($player)));
		}
		$session->file = null;
		$job = $edits->submit($player, $world, $steps, 1, null);
		self::assertStringNotContainsString('//cancel', $player->messages[0]);
		try{
			$commands = new ClipboardCommands($edits);
			(new ReflectionMethod($commands, 'clear'))->invoke($commands, $player);
			self::fail('Allowed clipboard replacement during a job');
		}catch(\RuntimeException){
			self::assertSame($job, $edits->editor->active(Sessions::owner($player)));
		}
		for($i = 0; $i < 5 && !$job->isFinished(); ++$i){
			$edits->editor->tick();
		}
		self::assertSame($session, $edits->idleSession($player));
		self::assertSame('[WE] Schematic prepared. Saving...', end($player->messages));
	}

	public function testEditorTaskRunsOnlyWhileJobsExist() : void{
		$plugin = (new ReflectionClass(Main::class))->newInstanceWithoutConstructor();
		$scheduler = new TaskScheduler('AsyncWorldEdit test');
		$scheduler->setEnabled(true);
		(new ReflectionProperty(PluginBase::class, 'scheduler'))->setValue($plugin, $scheduler);
		$editor = new Editor(new Settings(), (new ReflectionMethod(Main::class, 'editActivity'))->getClosure($plugin));
		(new ReflectionProperty(Main::class, 'editor'))->setValue($plugin, $editor);
		$task = new ReflectionProperty(Main::class, 'editTask');
		self::assertNull($task->getValue($plugin));

		$world = new MemoryWorld();
		$steps = (static function() : \Generator{
			yield [0, 0, 0, BlockValue::of(1), null];
			yield [1, 0, 0, BlockValue::of(1), null];
		})();
		$job = $editor->submit('api', $world, $steps, 2, new Region(0, 0, 0, 1, 0, 0));
		$handler = $task->getValue($plugin);
		self::assertNotNull($handler);
		for($tick = 1; $tick < 4; ++$tick){
			$scheduler->mainThreadHeartbeat($tick);
		}
		self::assertSame('completed', $job->status->value);
		self::assertNull($task->getValue($plugin));
		self::assertFalse($scheduler->isQueued($handler));

		$undo = $editor->restore('api', $world);
		self::assertNotNull($task->getValue($plugin));
		for($tick = 4; $tick < 8; ++$tick){
			$scheduler->mainThreadHeartbeat($tick);
		}
		self::assertSame('completed', $undo->status->value);
		self::assertSame(0, $world->read(0, 0, 0)->state);
		self::assertNull($task->getValue($plugin));
		$editor->shutdown();
		$scheduler->shutdown();
	}

	public function testDisableAfterPartialEnableStopsEditingWithoutWorkers() : void{
		$plugin = (new ReflectionClass(Main::class))->newInstanceWithoutConstructor();
		$editor = new Editor(new Settings());
		(new ReflectionProperty(Main::class, 'editor'))->setValue($plugin, $editor);
		(new ReflectionMethod(Main::class, 'onDisable'))->invoke($plugin);
		self::assertTrue((new ReflectionProperty(Editor::class, 'closed'))->getValue($editor));
	}

	public function testOutlinePacketsFollowSelectionAndConnectionLifetime() : void{
		$scheduler = new TaskScheduler('Outline test');
		$scheduler->setEnabled(true);
		$sessions = new Sessions(1048576);
		$outlines = new Outlines($scheduler, $sessions);
		$world = new class extends World{
			public function __construct(){}
			public function getDimension() : \quark\world\Dimension{ return new \quark\world\Dimension('test:world', 0, 0, 256); }
			public function getFolderName() : string{ return 'outline-test'; }
			public function isLoaded() : bool{ return true; }
		};
		(new ReflectionProperty(World::class, 'worldId'))->setValue($world, 1200);
		$player = new class($world) extends Player{
			public bool $connected = true;
			public \quark\network\mcpe\NetworkSession $network;
			public function getNetworkSession() : \quark\network\mcpe\NetworkSession{ return $this->network; }
			private UuidInterface $testUuid;
			public function __construct(public World $testWorld){ $this->testUuid = Uuid::uuid4(); }
			public function __destruct(){}
			public function getUniqueId() : UuidInterface{ return $this->testUuid; }
			public function getWorld() : World{ return $this->testWorld; }
			public function isConnected() : bool{ return $this->connected; }
			public function hasPermission(\quark\permission\Permission|string $name) : bool{ return true; }
		};
		$task = new ReflectionProperty(Outlines::class, 'task');
		$outlines->refresh($player);
		self::assertNull($task->getValue($outlines));

		$session = $sessions->get($player);
		$session->worldId = QuarkWorld::worldId($world);
		$session->first = [0, 0, 0];
		$session->second = [2, 2, 2];
		$outlines->refresh($player);
		$handler = $task->getValue($outlines);
		self::assertNotNull($handler);
		self::assertSame(20, $handler->getPeriod());
		$outlines->refresh($player);
		self::assertSame($handler, $task->getValue($outlines));

		$packets = [];
		$player->network = $this->createMock(\quark\network\mcpe\NetworkSession::class);
		$hook = null;
		$send = static function(PrimitiveShapesPacket $packet, ?\Closure $condition = null) use (&$packets, &$hook) : bool{
			if(($hook !== null && !$hook()) || ($condition !== null && !$condition())){
				return false;
			}
			$decoded = new PrimitiveShapesPacket();
			$decoded->decode(new ByteBufferReader(EncodedPacket::encode($packet)));
			$packets[] = $decoded->getShapes();
			return true;
		};
		$player->network->method('sendDataPacket')->willReturnCallback(static fn($packet) => $send($packet));
		$player->network->method('sendDataPacketIf')->willReturnCallback($send);
		$scheduler->mainThreadHeartbeat(20);
		$scheduler->mainThreadHeartbeat(40);
		self::assertCount(1, $packets);
		self::assertCount(12, $packets[0]);
		$corners = [];
		foreach($packets[0] as $line){
			foreach([$line->getLocation(), $line->getPayload()->getLineEndLocation()] as $point){
				$key = implode(',', [$point->x, $point->y, $point->z]);
				$corners[$key] = ($corners[$key] ?? 0) + 1;
			}
		}
		self::assertCount(8, $corners);
		self::assertSame(3, $corners['3,3,3']);
		self::assertSame(3, $corners['0,0,0']);
		$hook = static fn() => false;
		$session->outline = false;
		$outlines->refresh($player);
		self::assertCount(1, $packets);
		self::assertSame($handler, $task->getValue($outlines));
		$hook = null;
		$scheduler->mainThreadHeartbeat(60);
		self::assertCount(12, $packets[1]);
		foreach($packets[1] as $i => $remove){
			self::assertNull($remove->getType());
			self::assertSame($packets[0][$i]->getNetworkId(), $remove->getNetworkId());
		}
		self::assertNull($task->getValue($outlines));
		self::assertFalse($scheduler->isQueued($handler));
		$session->outline = true;
		$outlines->refresh($player);
		$hook = static function() use ($session, $outlines, $player) : bool{
			$session->clearSelection();
			$outlines->refresh($player);
			return true;
		};
		$scheduler->mainThreadHeartbeat(80);
		self::assertCount(2, $packets, 'A cleared selection must not be queued by an in-flight send');
		self::assertNull($task->getValue($outlines));
		$hook = null;
		$session->select(new Region(-3, 2, 1, -3, 2, 1));
		$outlines->refresh($player);
		$scheduler->mainThreadHeartbeat(100);
		self::assertCount(3, $packets);
		$session->second = [5, 2, 1];
		$outlines->refresh($player);
		$scheduler->mainThreadHeartbeat(120);
		self::assertSame(6.0, $packets[3][0]->getPayload()->getLineEndLocation()->x);
		self::assertSame($packets[2][0]->getNetworkId(), $packets[3][0]->getNetworkId());
		$session->shape = 'ellipsoid';
		$outlines->refresh($player);
		self::assertNull($packets[4][0]->getType());
		$session->shape = 'cuboid';
		$outlines->refreshLater($player);
		$player->connected = false;
		$outlines->forget($player);
		$replacement = clone $player;
		$replacement->connected = true;
		$outlines->refresh($replacement);
		$scheduler->mainThreadHeartbeat(121);
		$scheduler->mainThreadHeartbeat(140);
		self::assertCount(6, $packets);
		$other = clone $world;
		(new ReflectionProperty(World::class, 'worldId'))->setValue($other, 1201);
		$outlines->refreshLater($replacement);
		$replacement->testWorld = $other;
		$scheduler->mainThreadHeartbeat(141);
		self::assertNull($packets[6][0]->getType());
		self::assertNull($task->getValue($outlines));
		$outlines->refreshLater($replacement);
		$replacement->testWorld = $world;
		$scheduler->mainThreadHeartbeat(142);
		$scheduler->mainThreadHeartbeat(162);
		self::assertCount(8, $packets);
		$outlines->close();
		self::assertNull($packets[8][0]->getType());
		self::assertNull($task->getValue($outlines));
		$scheduler->shutdown();
	}

	public function testMigratedConfigLoadsThroughQuarkToml() : void{
		$path = sys_get_temp_dir() . "/awe-config-" . bin2hex(random_bytes(6)) . ".toml";
		$migrated = Settings::migrate(["budgetMicros" => 900, "historyEntries" => 7, "blocksPerTick" => 64], (string) file_get_contents(dirname(__DIR__) . "/resources/config.toml"));
		file_put_contents($path, (string) $migrated);
		try{
			$settings = Settings::fromConfig((new \quark\utils\Config($path, \quark\utils\Config::TOML))->getAll());
			self::assertSame(900, $settings->budgetMicros);
			self::assertSame(7, $settings->historyEntries);
			self::assertSame(16, $settings->maxJobs);
		}finally{
			unlink($path);
		}
	}
}

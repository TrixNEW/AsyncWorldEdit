<?php

declare(strict_types=1);

namespace Trix\WorldEdit\tests;

use Trix\WorldEdit\Settings;
use Trix\WorldEdit\engine\BlockValue;
use Trix\WorldEdit\engine\ChunkPlan;
use Trix\WorldEdit\engine\Editor;
use Trix\WorldEdit\engine\Job;
use Trix\WorldEdit\engine\Operations;
use Trix\WorldEdit\geometry\Region;
use Trix\WorldEdit\pattern\Pattern;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MemoryWorld.php';
require_once __DIR__ . '/EditorTest.php';

final class ChunkPreparationTest extends TestCase{
	/** A strip of $count chunks along X, one block deep. */
	private static function strip(int $count, int $from = 0) : Region{
		return new Region($from * 16, 0, 0, ($from + $count) * 16 - 1, 0, 0);
	}

	private function fill(Editor $editor, MemoryWorld $world, Region $region, string $owner = 'a', ?\Closure $onProgress = null) : Job{
		return $editor->submit($owner, $world, Operations::fill($world, $region, Pattern::parse('stone', static fn(string $name) : int => 1)), $region->volume(), $region, onProgress: $onProgress);
	}

	private static function mark(MemoryWorld $world, string $state, int $count, int $from = 0) : void{
		for($x = $from; $x < $from + $count; ++$x){
			$world->chunks[ChunkPlan::key($x, 0)] = $state;
		}
	}

	private function assertUntouched(MemoryWorld $world) : void{
		self::assertSame(0, $world->writes, 'A block was written');
		self::assertSame([], $world->retained, 'Chunks are still retained');
		self::assertGreaterThan(0, $world->releases);
	}

	public function testChunkKeysRoundTripNegativeCoordinates() : void{
		foreach([[0, 0], [-1, 5], [5, -1], [-30000000, 30000000], [1875000, -1875000]] as [$x, $z]){
			$key = ChunkPlan::key($x, $z);
			self::assertSame([$x, $z], [ChunkPlan::x($key), ChunkPlan::z($key)]);
		}
		$plan = ChunkPlan::region(new Region(-17, 0, -17, 16, 0, 16), true, 100);
		self::assertSame(16, $plan->count());
		self::assertCount(16, array_unique($plan->keys));
	}

	public function testColdAndMissingChunksAreReadyAndRetainedBeforeTheFirstWrite() : void{
		$world = new MemoryWorld();
		self::mark($world, 'cold', 3);
		self::mark($world, 'missing', 3, 3);
		$checked = false;
		$world->afterWrite = function() use ($world, &$checked) : void{
			$checked = true;
			self::assertSame([], $world->chunks, 'Wrote before every chunk was prepared');
			self::assertCount(6, $world->retained, 'Chunks must stay retained while editing');
		};
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(6));
		EditorTest::settle($editor, $job);
		self::assertTrue($checked);
		self::assertSame('completed', $job->status->value, (string) $job->error);
		self::assertSame(6 * 16, $job->changed);
		self::assertSame(3, $world->loads);
		self::assertSame(3, $world->generations);
		self::assertSame([], $world->retained);
		self::assertSame(6, $world->peakRetained);
	}

	public function testLoadedChunksNeedNoPreparationWork() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(4));
		$editor->tick();
		self::assertSame(0, $world->loads + $world->generations);
		self::assertSame(4, $job->chunksReady);
		EditorTest::settle($editor, $job);
		self::assertSame('completed', $job->status->value);
	}

	public function testPreparationOverBudgetDefersTheFirstWrite() : void{
		$world = new MemoryWorld();
		$world->onPrepare = static function() : void{ usleep(20000); };
		$editor = new Editor(new Settings(budgetMicros: 10000));
		$job = $this->fill($editor, $world, self::strip(2));
		$editor->tick();
		self::assertSame(1, $job->chunksReady);
		$editor->tick();
		self::assertTrue($job->prepared);
		self::assertSame(0, $world->writes);
		$editor->forget('a');
		self::assertSame('cancelled', $job->status->value);
		$this->assertUntouched($world);
	}

	public function testCancellationDuringPreparationStopsBeforeTheNextChunk() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(4));
		$world->onPrepare = $job->cancel(...);
		$editor->tick();
		self::assertSame('cancelled', $job->status->value);
		self::assertSame(1, $world->peakRetained);
		$this->assertUntouched($world);
	}

	public function testCancellingReadyJobDoesNotStartItsGenerator() : void{
		$world = new MemoryWorld();
		$world->onPrepare = static function() : void{ usleep(20000); };
		$editor = new Editor(new Settings(budgetMicros: 10000));
		$started = false;
		$steps = (static function() use (&$started) : \Generator{
			$started = true;
			yield null;
		})();
		$job = $editor->submit('a', $world, $steps, 1, self::strip(1));
		$editor->tick();
		self::assertTrue($job->prepared);
		$job->cancel();
		$editor->tick();
		self::assertFalse($started);
		self::assertSame('cancelled', $job->status->value);
		$this->assertUntouched($world);
	}

	public function testGenerationConcurrencyAndStartsAreBounded() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 20);
		$editor = new Editor(new Settings(chunkConcurrency: 3, chunkStartsPerTick: 2));
		$job = $this->fill($editor, $world, self::strip(20));
		$editor->tick();
		self::assertLessThanOrEqual(2, $world->generations, 'Started more chunks than starts-per-tick in one tick');
		EditorTest::settle($editor, $job);
		self::assertSame('completed', $job->status->value, (string) $job->error);
		self::assertSame(20, $world->generations);
		self::assertLessThanOrEqual(3, $world->peakGenerating);
		self::assertSame(3, $world->peakGenerating);
	}

	public function testConcurrencyIsSharedBetweenJobs() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 12);
		$editor = new Editor(new Settings(chunkConcurrency: 3, chunkStartsPerTick: 8));
		$first = $this->fill($editor, $world, self::strip(6), 'a');
		$second = $this->fill($editor, $world, self::strip(6, 6), 'b');
		EditorTest::settle($editor, $first);
		EditorTest::settle($editor, $second);
		self::assertSame('completed', $first->status->value, (string) $first->error);
		self::assertSame('completed', $second->status->value, (string) $second->error);
		self::assertSame(3, $world->peakGenerating);
	}

	public function testGenerationTimeoutStartsWhenAChunkRequestIsPending() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 2);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings(budgetMicros: 10000, chunkConcurrency: 1, chunkTimeoutSeconds: 1));
		$first = $this->fill($editor, $world, self::strip(1));
		$second = $this->fill($editor, $world, self::strip(1, 1), 'b');
		$editor->tick();
		self::assertSame(1, $first->pendingChunks());
		self::assertSame(0, $second->pendingChunks());
		$second->progressAt = hrtime(true) - 2_000_000_000;
		$editor->tick();
		self::assertFalse($second->isFinished());
		$first->progressAt = hrtime(true) - 2_000_000_000;
		EditorTest::settle($editor, $first);
		self::assertSame('failed', $first->status->value);
		self::assertStringContainsString('Timed out waiting for chunks', $first->error ?? '');
		EditorTest::settle($editor, $second);
		self::assertSame('completed', $second->status->value);
	}

	public function testGenerationDisabledFailsBeforeAnyWrite() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 1, 3);
		$editor = new Editor(new Settings(generateChunks: false));
		$job = $this->fill($editor, $world, self::strip(6));
		EditorTest::settle($editor, $job);
		self::assertSame('failed', $job->status->value);
		self::assertStringContainsString('not generated', (string) $job->error);
		$this->assertUntouched($world);
		self::assertSame([], $world->touched);
	}

	public function testLoadingDisabledFailsBeforeAnyWrite() : void{
		$world = new MemoryWorld();
		self::mark($world, 'cold', 1, 5);
		$editor = new Editor(new Settings(loadChunks: false, generateChunks: false));
		$job = $this->fill($editor, $world, self::strip(6));
		EditorTest::settle($editor, $job);
		self::assertSame('failed', $job->status->value);
		$this->assertUntouched($world);
	}

	public function testReadOnlyPlansNeverGenerate() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 1, 2);
		$editor = new Editor(new Settings());
		$region = self::strip(4);
		$job = $editor->submit('a', $world, Operations::distribution($world, $region, null), $region->volume(), null, chunks: ChunkPlan::region($region, false, 100));
		EditorTest::settle($editor, $job);
		self::assertSame('failed', $job->status->value);
		self::assertSame(0, $world->generations);
		self::assertSame([], $world->retained);
	}

	public function testGenerationFailureLeavesTheWorldUntouched() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 4);
		$world->generationFailures[ChunkPlan::key(2, 0)] = 'Chunk 2,0 failed to generate: boom';
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(6));
		EditorTest::settle($editor, $job);
		self::assertSame('failed', $job->status->value);
		self::assertStringContainsString('boom', (string) $job->error);
		$this->assertUntouched($world);
		self::assertSame([], $world->touched, 'Nothing may be read or written when preparation fails');
		self::assertNull($editor->history->top("a\0test", false), 'A failed preparation must leave no history');
		self::assertNull($editor->active('a'));
		$retry = $this->fill($editor, new MemoryWorld(), self::strip(1));
		EditorTest::settle($editor, $retry);
		self::assertSame('completed', $retry->status->value);
	}

	public function testCancellationWhilePreparingReleasesEverything() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 6);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(6));
		$editor->tick();
		self::assertSame('preparing', $job->status->value);
		self::assertNotSame([], $world->retained);
		$job->cancel();
		$editor->tick();
		self::assertSame('cancelled', $job->status->value);
		$this->assertUntouched($world);
		self::assertSame([], $world->generating);
		self::assertNull($editor->active('a'));
	}

	public function testWorldUnloadWhilePreparingCancelsTheJob() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 6);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(6));
		$editor->tick();
		$world->valid = false;
		$editor->cancelWorld($world->id());
		self::assertSame('cancelled', $job->status->value);
		self::assertSame(0, $world->writes);
		self::assertSame([], $world->retained);
	}

	public function testWorldUnloadedBetweenTicksCancelsTheJob() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 6);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(6));
		$editor->tick();
		$world->valid = false;
		$editor->tick();
		self::assertSame('cancelled', $job->status->value);
		self::assertSame([], $world->retained);
	}

	public function testOverlappingRegionIsRefusedWhilePreparing() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 4);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings());
		$first = $this->fill($editor, $world, self::strip(4), 'a');
		$editor->tick();
		try{
			$this->fill($editor, $world, self::strip(2, 3), 'b');
			self::fail('Accepted an overlapping region');
		}catch(\RuntimeException $e){
			self::assertStringContainsString('owns this region', $e->getMessage());
		}
		$disjoint = $this->fill($editor, $world, self::strip(2, 10), 'c');
		$first->cancel();
		$disjoint->cancel();
		$editor->tick();
	}

	public function testOwnerDisconnectingWhilePreparingCancelsButNotWhileEditing() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 4);
		$world->generationPolls = 50;
		$editor = new Editor(new Settings());
		$job = $this->fill($editor, $world, self::strip(4));
		$editor->tick();
		$editor->forget('a');
		self::assertSame('cancelled', $job->status->value);
		self::assertSame(0, $world->writes);
		self::assertSame([], $world->retained);
		self::assertNull($editor->active('a'));

		$ready = new MemoryWorld();
		$running = $this->fill($editor, $ready, self::strip(4));
		$editor->tick(8);
		self::assertSame('running', $running->status->value);
		$editor->forget('a');
		EditorTest::settle($editor, $running);
		self::assertSame('completed', $running->status->value);
		self::assertSame(4 * 16, $running->changed);
	}

	public function testChunkLimitIsEnforcedAtSubmission() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings(maxChunks: 4));
		$this->fill($editor, $world, self::strip(4));
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('limit is 4');
		$this->fill($editor, $world, self::strip(5, 10), 'b');
	}

	public function testLimitRejectionLeavesNoJobBehind() : void{
		$editor = new Editor(new Settings(maxChunks: 2));
		$world = new MemoryWorld();
		try{
			$this->fill($editor, $world, self::strip(3));
			self::fail('Accepted too many chunks');
		}catch(\InvalidArgumentException){
		}
		self::assertNull($editor->active('a'));
		self::assertFalse($editor->hasJobs());
		self::assertSame([], $world->retained);
	}

	public function testStalledGenerationTimesOutAndReleases() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 2);
		$world->generationPolls = PHP_INT_MAX;
		$editor = new Editor(new Settings(chunkTimeoutSeconds: 1));
		$job = $this->fill($editor, $world, self::strip(2));
		$editor->tick();
		self::assertSame('preparing', $job->status->value);
		usleep(1100000);
		$editor->tick();
		self::assertSame('failed', $job->status->value);
		self::assertStringContainsString('Timed out', (string) $job->error);
		$this->assertUntouched($world);
	}

	public function testUndoAndRedoPrepareOnlyChunksThatHoldChanges() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings());
		$stone = BlockValue::of(1);
		$steps = (static function() use ($world, $stone) : \Generator{
			foreach([0, 1000] as $x){
				$world->acquire($x >> 4, 0);
				yield [$x, 0, 0, $stone, $world->read($x, 0, 0)];
			}
		})();
		$job = $editor->submit('a', $world, $steps, 2, new Region(0, 0, 0, 1000, 0, 0));
		EditorTest::settle($editor, $job);
		self::assertSame(2, $job->changed);
		// The gap was never generated and the edited chunks have since unloaded.
		self::mark($world, 'missing', 62, 1);
		$world->chunks[ChunkPlan::key(0, 0)] = 'cold';
		$world->chunks[ChunkPlan::key(62, 0)] = 'cold';
		$world->retained = [];
		$world->peakRetained = 0;
		$undo = $editor->restore('a', $world);
		EditorTest::settle($editor, $undo);
		self::assertSame('completed', $undo->status->value, (string) $undo->error);
		self::assertSame(0, $world->read(1000, 0, 0)->state);
		self::assertSame(0, $world->generations, 'Undo must not generate chunks');
		self::assertSame(2, $world->loads);
		self::assertSame(2, $world->peakRetained);
		$redo = $editor->restore('a', $world, true);
		EditorTest::settle($editor, $redo);
		self::assertSame('completed', $redo->status->value, (string) $redo->error);
		self::assertSame(1, $world->read(0, 0, 0)->state);
		self::assertSame([], $world->retained);
	}

	public function testUndoFailsCleanlyWhenAChangedChunkIsGone() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings());
		EditorTest::settle($editor, $this->fill($editor, $world, self::strip(2)));
		self::mark($world, 'missing', 1, 1);
		$undo = $editor->restore('a', $world);
		EditorTest::settle($editor, $undo);
		self::assertSame('failed', $undo->status->value);
		self::assertSame(32, $world->writes);
		self::assertNotNull($editor->history->top("a\0test", false), 'A failed undo keeps its entry');
		$world->chunks = [];
		$again = $editor->restore('a', $world);
		EditorTest::settle($editor, $again);
		self::assertSame('completed', $again->status->value, (string) $again->error);
	}

	public function testProgressIsReportedWhilePreparingAndWhenPreparationEnds() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 4);
		$world->generationPolls = 4;
		$editor = new Editor(new Settings(chunkConcurrency: 1, progressSeconds: 0));
		$messages = [];
		$job = $this->fill($editor, $world, self::strip(4), onProgress: static function(Job $job) use (&$messages) : void{
			$messages[] = [$job->prepared, $job->chunksReady, $job->chunksTotal()];
		});
		EditorTest::settle($editor, $job);
		self::assertSame([[true, 4, 4]], $messages, 'The owner is told once when preparation ends, and progress seconds 0 mutes the rest');
	}

	public function testPeriodicProgressNeverBreaksTheJob() : void{
		$world = new MemoryWorld();
		$editor = new Editor(new Settings(progressSeconds: 1));
		$calls = 0;
		$job = $this->fill($editor, $world, self::strip(2), onProgress: static function() use (&$calls) : void{
			++$calls;
			throw new \RuntimeException('Player left');
		});
		$editor->tick(4);
		usleep(1100000);
		$editor->tick(4);
		self::assertGreaterThan(0, $calls);
		EditorTest::settle($editor, $job);
		self::assertSame('completed', $job->status->value);
		self::assertSame(2 * 16, $job->changed);
	}

	public function testJobWithoutBoundsNeverPreparesChunks() : void{
		$world = new MemoryWorld();
		self::mark($world, 'missing', 1);
		$editor = new Editor(new Settings());
		$steps = (static function() : \Generator{ yield null; return 1; })();
		$job = $editor->submit('a', $world, $steps, 1);
		EditorTest::settle($editor, $job);
		self::assertSame('completed', $job->status->value);
		self::assertSame(0, $world->generations + $world->loads);
	}

	public function testSettingsReportItsOwnLimitsToTheEditor() : void{
		$settings = new Settings();
		self::assertTrue($settings->loadChunks);
		self::assertTrue($settings->generateChunks);
		self::assertSame(1024, $settings->maxChunks);
	}
}

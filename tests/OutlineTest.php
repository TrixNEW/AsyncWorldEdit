<?php

declare(strict_types=1);

namespace Trix\WorldEdit\tests;

use Trix\WorldEdit\geometry\Region;
use Trix\WorldEdit\quark\Outlines;
use PHPUnit\Framework\TestCase;

final class OutlineTest extends TestCase{
	public function testSingleBlockEllipsoidMarksEachFaceOnce() : void{
		$points = iterator_to_array(Outlines::points(new Region(-2, 0, 3, -2, 0, 3, 'ellipsoid')));
		self::assertCount(6, $points);
		self::assertCount(6, array_unique(array_map(serialize(...), $points)));
	}

	public function testThinCurvedSelectionsIncludeBothEndsOfEachRun() : void{
		foreach(['ellipsoid', 'cylinder'] as $shape){
			foreach([1, 2, 5, 6, 7, 8, 12, 13, 10000] as $width){
				$region = new Region(-7, 4, -1, $width - 8, 4, -1, $shape);
				$points = iterator_to_array(Outlines::points($region));
				self::assertContains([-7.0, 4.5, -0.5], $points);
				self::assertContains([$width - 7.0, 4.5, -0.5], $points);
				self::assertCount(count($points), array_unique(array_map(serialize(...), $points)));
			}
		}
	}

	public function testOutlineSamplingHasConstantPacketBoundAtAnySelectionSize() : void{
		foreach(['cuboid','ellipsoid','cylinder'] as $shape){
			$region=new Region(-10000,-64,-10000,10000,319,10000,$shape);
			$points=iterator_to_array(Outlines::points($region));
			self::assertNotEmpty($points);
			self::assertLessThanOrEqual(72, count($points));
			self::assertCount(count($points), array_unique(array_map(serialize(...), $points)));
			foreach($points as [$x,$y,$z]){
				self::assertGreaterThanOrEqual($region->minX,$x); self::assertLessThanOrEqual($region->maxX+1,$x);
				self::assertGreaterThanOrEqual($region->minY,$y); self::assertLessThanOrEqual($region->maxY+1,$y);
				self::assertGreaterThanOrEqual($region->minZ,$z); self::assertLessThanOrEqual($region->maxZ+1,$z);
			}
		}
	}

	public function testCurvedOutlinesMarkExposedVoxelFaces() : void{
		foreach(['ellipsoid', 'cylinder'] as $shape){
			$region = new Region(-8, -1, -3, 8, 4, 4, $shape);
			foreach(Outlines::points($region) as $point){
				$face = array_keys(array_filter($point, static fn(float $component) : bool => floor($component) === $component));
				self::assertCount(1, $face);
				$positive = array_map(static fn(float $component) : int => (int) floor($component), $point);
				$negative = $positive;
				--$negative[$face[0]];
				self::assertNotSame($region->contains(...$positive), $region->contains(...$negative));
			}
		}
	}
}

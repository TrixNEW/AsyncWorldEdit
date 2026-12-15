<?php

declare(strict_types=1);

namespace Trix\WorldEdit\quark;

/** Outcome of one Quark population request, written by its promise callbacks on the main thread. */
final class ChunkRequest{
	public bool $done = false;
	public ?\Throwable $error = null;
}

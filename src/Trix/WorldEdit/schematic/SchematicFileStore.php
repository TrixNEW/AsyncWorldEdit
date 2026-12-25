<?php

declare(strict_types=1);

namespace Trix\WorldEdit\schematic;

use InvalidArgumentException;
use Closure;
use DirectoryIterator;
use RuntimeException;

final class SchematicFileStore{

	private string $directory;

	public function __construct(string $directory, private int $maxFileBytes = 16777216){
		if($maxFileBytes < 1){
			throw new InvalidArgumentException("Schematic file limit must be positive");
		}
		if(!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)){
			throw new RuntimeException("Cannot create schematic directory");
		}
		$this->directory = realpath($directory) ?: throw new RuntimeException("Cannot resolve schematic directory");
	}

	public function read(string $name) : string{
		$path = $this->path($name);
		if(!is_file($path)){
			throw new RuntimeException("Schematic does not exist");
		}
		$handle = @fopen($path, "rb");
		if($handle === false){
			throw new RuntimeException("Cannot open schematic");
		}
		try{
			$stat = fstat($handle);
			$this->path($name);
			$current = lstat($path);
			if($stat === false || $current === false || $stat['ino'] !== $current['ino'] || $stat['dev'] !== $current['dev'] || ($stat['mode'] & 0170000) !== 0100000){
				throw new RuntimeException('Schematic file changed while opening');
			}
			if($stat["size"] > $this->maxFileBytes){
				throw new RuntimeException("Schematic exceeds file size limit");
			}
			$bytes = stream_get_contents($handle, $this->maxFileBytes + 1);
			if($bytes === false || strlen($bytes) > $this->maxFileBytes){
				throw new RuntimeException("Cannot read schematic within file size limit");
			}
			return $bytes;
		}finally{
			fclose($handle);
		}
	}

	/** @param Closure(Closure(): void): void|null $commit */
	public function save(string $name, string $bytes, ?Closure $isCancelled = null, ?Closure $commit = null) : void{
		$path = $this->path($name);
		if(strlen($bytes) > $this->maxFileBytes){
			throw new RuntimeException("Schematic exceeds file size limit");
		}
		if($isCancelled !== null && $isCancelled()){
			throw new RuntimeException('Schematic save was cancelled');
		}
		$temp = $this->directory . DIRECTORY_SEPARATOR . '.awe-' . bin2hex(random_bytes(16));
		$handle = @fopen($temp, 'x+b');
		if($handle === false){
			throw new RuntimeException('Cannot create temporary schematic');
		}
		try{
			try{
				if(!@chmod($temp, 0600)){
					throw new RuntimeException('Cannot secure temporary schematic permissions');
				}
				$offset = 0;
				while($offset < strlen($bytes)){
					$written = fwrite($handle, substr($bytes, $offset));
					if($written === false || $written === 0){
						throw new RuntimeException("Cannot write schematic");
					}
					$offset += $written;
				}
				if(!fflush($handle) || !fsync($handle)){
					throw new RuntimeException("Cannot flush schematic");
				}
			}finally{
				fclose($handle);
			}
			$publish = function() use ($name, $isCancelled, $temp, $path) : void{
				$this->path($name);
				if($isCancelled !== null && $isCancelled()){
					throw new RuntimeException("Schematic save was cancelled");
				}
				if(!@rename($temp, $path)){
					throw new RuntimeException("Cannot atomically save schematic");
				}
			};
			if($commit === null){
				$publish();
			}else{
				$commit($publish);
			}
		}finally{
			if(is_file($temp)){
				@unlink($temp);
			}
		}
	}

	public static function validateName(string $name, bool $allowBare = false) : void{
		$extension = self::extension($name);
		$stem = $extension === null ? $name : substr($name, 0, -strlen($extension) - 1);
		if(($extension === null && !$allowBare) || !preg_match('/\A[a-z0-9][a-z0-9._ -]{0,127}(?<![. ])\z/i', $stem) || str_contains($stem, '..') || preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9]) *(?:\.|$)/i', $stem)){
			throw new InvalidArgumentException('Use a filename such as castle.schem or "Castle Spawn.mcstructure" from the schematics folder');
		}
	}

	public function loadName(string $name) : string{
		self::validateName($name, allowBare: true);
		if(self::extension($name) !== null){
			return $name;
		}
		$this->checkDirectory();
		$match = null;
		foreach(new DirectoryIterator($this->directory) as $entry){
			$extension = strtolower($entry->getExtension());
			$file = $entry->getFilename();
			if(($extension === 'schem' || $extension === 'mcstructure') && strcasecmp($name, substr($file, 0, -strlen($extension) - 1)) === 0 && !$entry->isLink() && $entry->isFile()){
				if($match !== null){
					throw new InvalidArgumentException('More than one schematic has that name. Use the full filename with its extension and capitalization.');
				}
				$match = $file;
			}
		}
		return $match ?? throw new RuntimeException('Schematic does not exist');
	}

	private static function extension(string $name) : ?string{
		$dot = strrpos($name, '.');
		$extension = $dot === false ? '' : strtolower(substr($name, $dot + 1));
		return in_array($extension, ['schem', 'mcstructure', 'schematic'], true) ? $extension : null;
	}

	private function checkDirectory() : void{
		clearstatcache(true, $this->directory);
		if(is_link($this->directory) || realpath($this->directory) !== $this->directory){
			throw new RuntimeException('Schematic directory was moved or replaced');
		}
	}

	private function path(string $name) : string{
		self::validateName($name);
		$this->checkDirectory();
		$path = $this->directory . DIRECTORY_SEPARATOR . $name;
		clearstatcache(true, $path);
		if(is_link($path) || (file_exists($path) && (!is_file($path) || realpath($path) !== $path))){
			throw new RuntimeException("Schematic path must be a regular file inside its directory");
		}
		return $path;
	}
}

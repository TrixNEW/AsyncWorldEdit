<?php

declare(strict_types=1);

namespace Trix\WorldEdit;

use quark\command\CommandSender;
use quark\utils\TextFormat as F;

final class Chat{
	private const PREFIX = F::DARK_GRAY . '[' . F::AQUA . F::BOLD . 'WE' . F::RESET . F::DARK_GRAY . '] ';

	public static function send(CommandSender $sender, string $message) : void{
		$sender->sendMessage(self::PREFIX . F::GRAY . $message . F::RESET);
	}

	public static function error(CommandSender $sender, string $message) : void{
		self::send($sender, F::RED . self::plain($message));
	}

	public static function value(string|int $value) : string{
		return F::AQUA . (is_int($value) ? number_format($value) : self::plain($value)) . F::GRAY;
	}

	public static function block(string $state) : string{
		[$name, $properties] = explode('[', self::plain($state), 2) + [1 => ''];
		if(str_starts_with($name, 'minecraft:')){
			$name = ucwords(str_replace('_', ' ', substr($name, 10)));
		}
		return F::WHITE . $name . F::GRAY . ($properties === '' ? '' : ' [' . $properties);
	}

	public static function plain(string $text) : string{
		return str_replace(["\r", "\n"], ' ', F::clean($text));
	}
}

<?php

declare(strict_types=1);

use Componenta\Filesystem\FilesystemEntryInterface;
use Componenta\Filesystem\Local\Tests\NativeStreamFactory;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require getenv('COMPONENTA_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/NativeStreamFactory.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Filesystem\\Local\\';
    if (!str_starts_with($class,$prefix)) return;
    $path = dirname(__DIR__).'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    if (is_file($path)) require $path;
});
$checks=0;
function same(mixed $expected,mixed $actual,string $description = ''): void { ++$GLOBALS['checks']; if($expected!==$actual)throw new RuntimeException($description.' '.var_export([$expected,$actual],true)); }
function fails(string $type,callable $call): Throwable { ++$GLOBALS['checks']; try{$call();}catch(Throwable $e){if($e instanceof $type)return $e;throw $e;}throw new RuntimeException('Expected '.$type); }
function paths(iterable $it): array { $result=array_map(static fn(FilesystemEntryInterface $entry)=>$entry->path->value,iterator_to_array($it,false));sort($result,SORT_STRING);return $result; }
function removeTree(string $path): void { if(is_link($path)||!is_dir($path)){unlink($path);return;} foreach(scandir($path) as $name){if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);}rmdir($path); }
$factories=[new NativeStreamFactory()]; if(class_exists(GuzzleHttp\Psr7\HttpFactory::class))$factories[]=new GuzzleHttp\Psr7\HttpFactory();

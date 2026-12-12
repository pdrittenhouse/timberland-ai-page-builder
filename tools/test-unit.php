<?php
/** Composer entrypoint: missing dev dependencies are an execution failure, never a green suite. */
declare(strict_types=1);
$binary=dirname(__DIR__).'/vendor/phpunit/phpunit/phpunit';
if(!is_file($binary)){fwrite(STDERR,"PHPUnit is not installed. Run composer install with development dependencies before running this suite. No tests executed.\n");exit(2);}
$command=escapeshellarg(PHP_BINARY).' '.escapeshellarg($binary).' --testsuite unit';
foreach(array_slice($argv,1)as $arg)$command.=' '.escapeshellarg($arg);
passthru($command,$exit);exit($exit);

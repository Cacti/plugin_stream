<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The service scripts are procedural and loop forever, so each loop is cut out of the
 * script with the PHP parser, its sleep() calls are redirected to a stub that counts
 * instead of waiting, and a stubbed heartbeat or supervise step ends the loop.
 */

class ReceiverReconnectStop extends RuntimeException {}

function receiver_reconnect_sleep($seconds)
{
	$GLOBALS['receiver_reconnect']['slept'][] = $seconds;
}

/**
 * Same signature as Cacti's db_check_reconnect(): the first argument is by reference,
 * so passing a literal raises an Error.
 */
function db_check_reconnect(mixed &$db_conn = false, bool $log = true): bool
{
	$GLOBALS['receiver_reconnect']['calls'][] = array('conn' => $db_conn, 'log' => $log);

	return true;
}

function receiver_reconnect_load(string $script, callable $select): void
{
	$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
	$nodes  = $parser->parse(file_get_contents(__DIR__ . '/../../service/' . $script));
	$keep   = $select($nodes);

	$traverser = new PhpParser\NodeTraverser();
	$traverser->addVisitor(new class extends PhpParser\NodeVisitorAbstract {
		public function leaveNode(PhpParser\Node $node)
		{
			if ($node instanceof PhpParser\Node\Expr\FuncCall
				&& $node->name instanceof PhpParser\Node\Name
				&& $node->name->toString() === 'sleep') {
				$node->name = new PhpParser\Node\Name('receiver_reconnect_sleep');
			}

			return null;
		}
	});
	$keep = $traverser->traverse($keep);

	$file = tempnam(sys_get_temp_dir(), 'stream-reconnect-test-');

	try {
		file_put_contents($file, (new PhpParser\PrettyPrinter\Standard())->prettyPrintFile($keep));
		require $file;
	} finally {
		unlink($file);
	}
}

beforeEach(function () {
	$GLOBALS['receiver_reconnect'] = array('calls' => array(), 'slept' => array(), 'heartbeats' => 0);
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['cacti_base']          = sys_get_temp_dir();
	$GLOBALS['reload']              = false;
});

it('checks the database connection with a variable and keeps supervising in the Linux service', function () {
	// Each stub is guarded on its own: another test file may already have loaded the
	// plugin's real stream_daemon_receivers(), and declaring it twice is a fatal error.
	if (!function_exists('register_process_start')) {
		function register_process_start() { return true; }
	}

	if (!function_exists('stream_daemon_receivers')) {
		function stream_daemon_receivers() { return array(); }
	}

	if (!function_exists('check_processes')) {
		function check_processes() { $GLOBALS['receiver_reconnect']['supervised'] = true; }
	}

	if (!function_exists('heartbeat_process')) {
		function heartbeat_process()
		{
			if (++$GLOBALS['receiver_reconnect']['heartbeats'] >= 2) {
				throw new ReceiverReconnectStop();
			}
		}
	}

	receiver_reconnect_load('stream-receiver', static function (array $nodes) {
		return array_values(array_filter($nodes, static function ($node) {
			return $node instanceof PhpParser\Node\Stmt\Function_ && $node->name->toString() === 'start';
		}));
	});

	ob_start();

	try {
		start(true);
		$this->fail('The service loop should have been stopped by the heartbeat stub.');
	} catch (ReceiverReconnectStop $e) {
		// expected: two full cycles ran
	} finally {
		ob_end_clean();
	}

	expect($GLOBALS['receiver_reconnect']['slept'])->toBe(array(300, 300))
		->and($GLOBALS['receiver_reconnect']['calls'])->toBe(array(
			array('conn' => false, 'log' => true),
			array('conn' => false, 'log' => true),
		))
		->and($GLOBALS['receiver_reconnect']['supervised'])->toBeTrue();
});

it('checks the database connection with a variable every thirtieth cycle in the FreeBSD service', function () {
	if (!function_exists('stream_freebsd_supervise')) {
		function stream_freebsd_supervise($initial)
		{
			$GLOBALS['receiver_reconnect']['supervise'][] = $initial;

			throw new ReceiverReconnectStop();
		}
	}

	receiver_reconnect_load('stream-receiver-freebsd', static function (array $nodes) {
		// the cycle counter's initialisation and the loop itself
		$loops = array_values(array_filter($nodes, static function ($node) {
			return $node instanceof PhpParser\Node\Stmt\Do_
				|| ($node instanceof PhpParser\Node\Stmt\Expression
					&& $node->expr instanceof PhpParser\Node\Expr\Assign
					&& $node->expr->var instanceof PhpParser\Node\Expr\Variable
					&& $node->expr->var->name === 'cycles');
		}));

		// the loop is wrapped in a function so that it can be run on its own
		return array(new PhpParser\Node\Stmt\Function_('receiver_reconnect_freebsd_loop', array('stmts' => $loops)));
	});

	try {
		receiver_reconnect_freebsd_loop();
	} catch (ReceiverReconnectStop $e) {
		// expected: the first supervise call ends the loop
	}

	expect(count($GLOBALS['receiver_reconnect']['slept']))->toBe(30)
		->and($GLOBALS['receiver_reconnect']['calls'])->toBe(array(
			array('conn' => false, 'log' => true),
		))
		->and($GLOBALS['receiver_reconnect']['supervise'])->toBe(array(false));
});

<?php
declare(strict_types=1);
ini_set('assert.exception', '1');
require __DIR__ . '/lib.php';

$now = new DateTimeImmutable('2026-12-07T12:00:00+01:00');
$future = '2027-01-01T00:00:00+01:00';
$past = '2026-11-01T00:00:00+01:00';

assert(parentStatus([], null, $now) === 'none');
assert(parentStatus([], '2026-10-01 08:00:00+02', $now) === 'registered'); // admin-set password, no code
assert(parentStatus([['state' => 'consumed', 'expires' => $past]], null, $now) === 'registered');
assert(parentStatus([['state' => 'available', 'expires' => $future]], null, $now) === 'open');
assert(parentStatus([['state' => 'available', 'expires' => $past]], null, $now) === 'expired');
assert(parentStatus([['state' => 'invalidated', 'expires' => $future]], null, $now) === 'none');
// renewed code: old expired + new open -> open; any consumed wins regardless of order
assert(parentStatus([['state' => 'available', 'expires' => $past], ['state' => 'available', 'expires' => $future]], null, $now) === 'open');
assert(parentStatus([['state' => 'available', 'expires' => $future], ['state' => 'consumed', 'expires' => $past]], null, $now) === 'registered');


echo "ok\n";

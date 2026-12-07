<?php
declare(strict_types=1);

// Pure status logic, kept separate so test.php can check it without a DB.

const RANK = ['registered' => 4, 'open' => 3, 'expired' => 2, 'none' => 1];

/** @param list<array{state:string,expires:string}> $codes */
function parentStatus(array $codes, ?string $lastLogin, DateTimeImmutable $now): string
{
    // Logged in counts too: admins can set a password without any code being consumed.
    if ($lastLogin !== null) return 'registered';
    $best = 'none';
    foreach ($codes as $c) {
        if ($c['state'] === 'consumed') return 'registered';
        if ($c['state'] !== 'available') continue; // invalidated = no usable code
        $s = new DateTimeImmutable($c['expires']) > $now ? 'open' : 'expired';
        if (RANK[$s] > RANK[$best]) $best = $s;
    }
    return $best;
}

/** @param list<string> $parentStatuses  -> noparent | none | partial | full */
function studentGroup(array $parentStatuses): string
{
    $n = count($parentStatuses);
    $reg = count(array_keys($parentStatuses, 'registered', true));
    return !$n ? 'noparent' : (!$reg ? 'none' : ($reg < $n ? 'partial' : 'full'));
}

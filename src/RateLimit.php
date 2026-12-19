<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Counts attempts per key in a sliding window, stored in <data>/ratelimit.php. */
final class RateLimit
{
    private readonly FileStore $store;

    public function __construct(string $dataDir)
    {
        $this->store = new FileStore($dataDir . '/ratelimit.php');
    }

    /** Records one attempt; false (and nothing recorded) when $max attempts were made in the last $seconds. */
    public function hit(string $key, int $max, int $seconds): bool
    {
        return $this->store->transaction(function (array &$d) use ($key, $max, $seconds): bool {
            $now = time();
            foreach ($d as $k => $times) {
                $d[$k] = array_values(array_filter((array) $times, fn ($t) => $t > $now - 86400));
                if ($d[$k] === []) {
                    unset($d[$k]);
                }
            }
            $recent = array_filter($d[$key] ?? [], fn ($t) => $t > $now - $seconds);
            if (count($recent) >= $max) {
                return false;
            }
            $d[$key][] = $now;
            return true;
        });
    }
}

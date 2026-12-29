<?php

declare(strict_types=1);

namespace Testcontainers\Modules;

use Docker\API\Model\ContainersCreatePostBody;

trait RdbmsEnvironment
{
    /**
     * @return array<string, string>
     */
    private static function parseEnvironment(ContainersCreatePostBody $containerConfig): array
    {
        $env = [];
        foreach ($containerConfig->getEnv() ?? [] as $entry) {
            if (!str_contains($entry, '=')) {
                unset($env[$entry]);
                continue;
            }

            $parts = explode('=', $entry, 2);
            $env[$parts[0]] = $parts[1] ?? '';
        }

        return $env;
    }

    /**
     * @param array<string, string> $env
     * @param string ...$keys Candidate variable names in precedence order.
     * @return array{bool, ?string} Whether a setting is configured, and its value if readable.
     */
    private static function readSetting(array $env, string ...$keys): array
    {
        foreach ($keys as $key) {
            $hasDirect = array_key_exists($key, $env);
            $hasFile = array_key_exists($key . '_FILE', $env);
            if (!$hasDirect && !$hasFile) {
                continue;
            }

            $value = $env[$key] ?? null;
            if ($value !== null && $value !== '') {
                return [true, $value];
            }

            if ($hasFile) {
                return [true, null];
            }
        }

        return [false, null];
    }
}

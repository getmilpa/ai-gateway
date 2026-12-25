<?php

/**
 * This file is part of Milpa AI Gateway — the dual-provider LLM client and agentic
 * tool-use runtime for the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/ai-gateway
 */

declare(strict_types=1);

namespace Milpa\AiGateway;

/**
 * On-demand tool discovery for small-window models: exposes full schemas only for
 * unlocked tools plus a `describe_tool` discovery door listing every discoverable name.
 */
final class LazyToolCatalogue
{
    /** System instruction appended when lazy tool discovery is enabled. */
    public const SYSTEM_HINT = "\n\nTOOLBOX: `describe_tool` lists discoverable tool names and descriptions. "
        . "Call it with a tool's name to obtain its full input schema and make the tool callable. "
        . 'Then call that tool with the arguments its schema declares.';

    /**
     * Offer callable tools only with their complete schemas, placing undiscovered names
     * and descriptions behind `describe_tool`.
     *
     * @param list<array<string, mixed>> $full
     * @param list<string>               $unlocked
     *
     * @return list<array<string, mixed>>
     */
    public static function project(array $full, array $unlocked): array
    {
        if ($full === []) {
            return [];
        }

        $lean = [];
        $discoverable = [];
        foreach ($full as $tool) {
            $name = (string) ($tool['name'] ?? '');
            $discoverable[] = $name . ': ' . (string) ($tool['description'] ?? '');
            if (\in_array($name, $unlocked, true)) {
                $lean[] = $tool;
            }
        }

        $lean[] = [
            'name' => 'describe_tool',
            'description' => "Return the full input schema of a tool by name and make it callable. Discoverable tools:\n"
                . implode("\n", $discoverable),
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string', 'description' => 'the tool to describe']],
                'required' => ['name'],
            ],
        ];

        return $lean;
    }

    /**
     * Resolve a `describe_tool` call or an auto-describe interception for a tool not yet
     * unlocked, updating `$unlocked` in place when found.
     *
     * @param array<string, mixed>       $functionArgs
     * @param list<array<string, mixed>> $summaries
     * @param list<string>               $unlocked
     *
     * @return array{output: string, unlocked: ?string}
     */
    public static function describe(
        string $functionName,
        array $functionArgs,
        array $summaries,
        array &$unlocked,
    ): array {
        $wanted = $functionName === 'describe_tool'
            ? (string) ($functionArgs['name'] ?? '')
            : $functionName;

        $schema = null;
        foreach ($summaries as $summary) {
            if ($summary['name'] === $wanted) {
                $schema = $summary['inputSchema'];

                break;
            }
        }

        if ($schema === null) {
            return [
                'output' => (string) json_encode(['error' => "no tool named «{$wanted}» — use the exact name shown"], JSON_UNESCAPED_UNICODE),
                'unlocked' => null,
            ];
        }

        if (!\in_array($wanted, $unlocked, true)) {
            $unlocked[] = $wanted;
        }

        return [
            'output' => (string) json_encode([
                'tool' => $wanted,
                'inputSchema' => $schema,
                'note' => "now call {$wanted} with the arguments this schema declares",
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'unlocked' => $wanted,
        ];
    }
}

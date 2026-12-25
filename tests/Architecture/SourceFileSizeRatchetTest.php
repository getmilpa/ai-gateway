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

namespace Milpa\AiGateway\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Structural complexity ratchet: no single source file under `src/` may exceed
 * {@see self::MAX_LINES} lines. Keeps orchestration, wire encoding, budgeting, and
 * transport separated into cohesive collaborators instead of drifting back into
 * multi-thousand-line monoliths.
 */
final class SourceFileSizeRatchetTest extends TestCase
{
    public const MAX_LINES = 900;

    public function testNoSourceFileExceedsTheLineCeiling(): void
    {
        $srcDir = \dirname(__DIR__, 2) . '/src';
        self::assertDirectoryExists($srcDir);

        $violations = self::findViolations($srcDir, self::MAX_LINES);
        self::assertSame([], $violations, "Source files exceeding " . self::MAX_LINES . " lines:\n" . implode("\n", $violations));
    }

    public function testRatchetDetectsAnOversizedSourceFile(): void
    {
        $tmpDir = sys_get_temp_dir() . '/milpa-ai-gateway-ratchet-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        try {
            $oversized = $tmpDir . '/Oversized.php';
            file_put_contents($oversized, "<?php\n" . str_repeat("// line\n", self::MAX_LINES));
            $violations = self::findViolations($tmpDir, self::MAX_LINES);
            self::assertCount(1, $violations);
            self::assertStringContainsString('Oversized.php', $violations[0]);
        } finally {
            @unlink($tmpDir . '/Oversized.php');
            @rmdir($tmpDir);
        }
    }

    /**
     * @return list<string>
     */
    private static function findViolations(string $directory, int $ceiling): array
    {
        $violations = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = \count(file($file->getPathname()) ?: []);
            if ($lines > $ceiling) {
                $relative = ltrim(substr($file->getPathname(), \strlen($directory)), '/');
                $violations[] = sprintf('%s (%d lines > %d)', $relative, $lines, $ceiling);
            }
        }

        sort($violations);

        return $violations;
    }
}

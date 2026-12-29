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

namespace Milpa\AiGateway\Tests;

use Milpa\AiGateway\ContextWindowBudget;
use Milpa\AiGateway\LlmService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Eliding a result rewrites text the provider already read, so everything after it is read again.
 *
 * Measured on a local resident: one request that crossed the budget replaced three results of 81, 81 and 244 bytes by
 * stubs of about the same size, saved almost nothing and lost 52,630 cached tokens; the next request elided the next
 * result and lost them again. Elision now skips what saves little, elides in one batch down to a lower target, and
 * repeats exactly that batch while the leg still fits.
 */
final class ElisionKeepsThePromptPrefixTest extends TestCase
{
    private const CONTEXT = 16000;
    /** 75 % of the declared context. */
    private const BUDGET = 12000;

    private ContextWindowBudget $budget;

    protected function setUp(): void
    {
        $this->budget = new ContextWindowBudget(new LlmService('', 'fixture', 'openai'), self::CONTEXT);
    }

    /** What rode in the measured request, and the size a stub would have had. */
    public static function shortResults(): iterable
    {
        yield 'shorter than its stub' => ['work_claim', '{"ok":true}'];
        yield 'as long as its stub' => ['db_rollback', '{"ok":true,"executed":[],"skipped":[],"rolledBack":["0001_create_rental_tables"]}'];
        yield 'at the edge of what is worth it' => ['db_status', str_repeat('s', \mb_strlen(self::stub('db_status')) + 256)];
        yield 'counted in characters, not bytes' => ['db_status', str_repeat('ñ', \mb_strlen(self::stub('db_status')) + 256)];
    }

    #[DataProvider('shortResults')]
    public function testAShortResultIsNeverElidedWhileTheBulkyOnesAre(string $tool, string $short): void
    {
        $history = [self::system(), ...self::fatResults(1), ...self::exchange('short', $tool, $short), ...self::fatResults(8, from: 2)];

        $sent = $this->budget->boundProjection($history, [], 9);

        self::assertSame($short, self::contentOf($sent, 'short'));
        self::assertSame(self::stub('fat_tool'), self::contentOf($sent, 'r1'));
        self::assertSame(self::stub('fat_tool'), self::contentOf($sent, 'r2'), 'the ones after it still elide');
        self::assertLessThanOrEqual(self::BUDGET, self::estimate($sent));
    }

    public function testOneCharacterOverTheEdgeIsElided(): void
    {
        $long = str_repeat('s', \mb_strlen(self::stub('db_status')) + 257);
        $sent = $this->budget->boundProjection([self::system(), ...self::exchange('edge', 'db_status', $long), ...self::fatResults(9)], [], 9);

        self::assertSame(self::stub('db_status'), self::contentOf($sent, 'edge'));
    }

    /** The batch at step N leaves room, so the requests after it only add to the one before. */
    public function testAfterTheBatchTheNextRequestsExtendTheOneBeforeByteForByte(): void
    {
        $history = [self::system(), ...self::fatResults(9)];
        $previous = $this->budget->boundProjection($history, [], 9);
        $elided = self::elided($previous);
        self::assertGreaterThan(0, $elided, 'the control: the batch fired');
        self::assertLessThanOrEqual((int) floor(self::BUDGET * 0.85), self::estimate($previous));

        foreach ([10, 11] as $step) {
            $history = [...$history, ...self::exchange("n{$step}", 'small_tool', str_repeat('n', 2400))];
            self::assertGreaterThan(self::BUDGET, self::estimate($history), 'the control: the whole history does not fit');
            $sent = $this->budget->boundProjection($history, [], $step);

            self::assertLessThanOrEqual(self::BUDGET, self::estimate($sent));
            self::assertSame($previous, \array_slice($sent, 0, \count($previous)), "step {$step} moved the prefix");
            self::assertSame($elided, self::elided($sent));
            $previous = $sent;
        }
    }

    /** When the leg grows past the budget again, a new batch follows the first and nothing it elided comes back. */
    public function testAGrowingLegElidesInFewBatchesAndNeverGivesOneBack(): void
    {
        $history = [self::system()];
        $moved = 0;
        $previous = [];
        $before = [];
        for ($n = 1; $n <= 40; ++$n) {
            $history = [...$history, ...self::exchange("g{$n}", 'fat_tool', "RESULT-{$n}-" . str_repeat('x', 2400))];
            $sent = $this->budget->boundProjection($history, [], $n);
            $now = array_keys(array_filter($sent, self::isStub(...)));
            self::assertLessThanOrEqual(self::BUDGET, self::estimate($sent), "step {$n}");
            self::assertSame($before, array_values(array_intersect($before, $now)), "step {$n} gave a result back");
            $moved += $previous === \array_slice($sent, 0, \count($previous)) ? 0 : 1;
            [$previous, $before] = [$sent, $now];
        }

        self::assertGreaterThan(20, \count($before), 'the control: most of the leg was elided');
        self::assertLessThanOrEqual(10, $moved, 'one batch every few steps, not one per step');
    }

    /** A request fattened once elides; when it fits again the whole history travels, and the next batch starts from there. */
    public function testAPassingPeakGivesTheFullResultsBack(): void
    {
        $history = [self::system()];
        for ($n = 1; $n <= 17; ++$n) {
            $history = [...$history, ...self::exchange("p{$n}", 'fat_tool', "RESULT-{$n}-" . str_repeat('x', 2400))];
        }
        $peak = $this->budget->boundProjection([...$history, ['role' => 'user', 'content' => str_repeat('N', 20000)]], [], 5);

        self::assertGreaterThan(0, self::elided($peak), 'the control: the peak elided');
        self::assertSame($history, $this->budget->boundProjection($history, [], 6));

        foreach ([18, 19] as $n) {
            $history = [...$history, ...self::exchange("p{$n}", 'fat_tool', "RESULT-{$n}-" . str_repeat('x', 2400))];
        }
        self::assertGreaterThan(self::BUDGET, self::estimate($history), 'the control: the leg itself outgrew the budget');
        $grown = $this->budget->boundProjection($history, [], 7);

        self::assertSame((new ContextWindowBudget(new LlmService('', 'fixture', 'openai'), self::CONTEXT))->boundProjection($history, [], 7), $grown);
        self::assertGreaterThan(0, self::elided($grown));
        self::assertLessThan(self::elided($peak), self::elided($grown), 'the control: the peak had reached further');
    }

    public function testANewLegStartsWithoutTheMarkOfTheLastOne(): void
    {
        $this->budget->boundProjection([self::system(), ...self::fatResults(14)], [], 14);
        $next = [self::system(), ...self::fatResults(9)];
        $marked = $this->budget->boundProjection($next, [], 1);

        $this->budget->resetLeg();
        $fresh = $this->budget->boundProjection($next, [], 1);

        self::assertSame((new ContextWindowBudget(new LlmService('', 'fixture', 'openai'), self::CONTEXT))->boundProjection($next, [], 1), $fresh);
        self::assertGreaterThan(self::elided($fresh), self::elided($marked), 'the control: the old mark reached further');
    }

    public function testTheHistoryItIsHandedIsNeverChanged(): void
    {
        $history = [self::system(), ...self::fatResults(12)];
        $copy = unserialize(serialize($history));

        self::assertNotSame($history, $this->budget->boundProjection($history, [], 12));
        self::assertSame($copy, $history);
    }

    public function testTheNewestFourResultsStayEvenWhenNothingFits(): void
    {
        $budget = new ContextWindowBudget(new LlmService('', 'fixture', 'openai'), 40);
        $history = [self::system(), ...self::fatResults(7)];

        $sent = $budget->boundProjection($history, [], 7);

        self::assertSame(3, self::elided($sent));
        foreach ([4, 5, 6, 7] as $n) {
            self::assertStringStartsWith("RESULT-{$n}-", self::contentOf($sent, "r{$n}"));
        }
    }

    /** @return array<string, mixed> */
    private static function system(): array
    {
        return ['role' => 'system', 'content' => 'You are the fixture.'];
    }

    /** @return list<array<string, mixed>> */
    private static function fatResults(int $count, int $from = 1): array
    {
        $messages = [];
        for ($n = $from; $n < $from + $count; ++$n) {
            $messages = [...$messages, ...self::exchange("r{$n}", 'fat_tool', "RESULT-{$n}-" . str_repeat('x', 6000))];
        }

        return $messages;
    }

    /** @return list<array<string, mixed>> a call and its result, as the loop appends them */
    private static function exchange(string $id, string $tool, string $content): array
    {
        return [
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => $id, 'name' => $tool, 'content' => $content],
        ];
    }

    private static function stub(string $tool): string
    {
        return "[elided to fit the model window — re-invoke {$tool} for the full value]";
    }

    /** @param array<string, mixed> $message */
    private static function isStub(array $message): bool
    {
        return $message['role'] === 'tool' && str_starts_with((string) $message['content'], '[elided to fit');
    }

    /** @param list<array<string, mixed>> $messages */
    private static function elided(array $messages): int
    {
        return \count(array_filter($messages, self::isStub(...)));
    }

    /** @param list<array<string, mixed>> $messages */
    private static function contentOf(array $messages, string $id): string
    {
        foreach ($messages as $message) {
            if (($message['tool_call_id'] ?? null) === $id) {
                return (string) $message['content'];
            }
        }
        self::fail("no result {$id} in the request");
    }

    /**
     * The ruler of the budget: serialized characters over four.
     *
     * @param list<array<string, mixed>> $messages
     */
    private static function estimate(array $messages): int
    {
        return intdiv(array_sum(array_map(static fn (array $m): int => mb_strlen((string) json_encode($m, \JSON_UNESCAPED_UNICODE)), $messages)), 4);
    }
}

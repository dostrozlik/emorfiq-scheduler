<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Tooling\CommitMessage;

use Emorfiq\Tooling\CommitMessage\ConventionalCommitValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConventionalCommitValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validMessages(): iterable
    {
        yield 'chore without body' => ['chore: init'];
        yield 'scope' => ["feat(mutex): add redis implementation\n\nWhy."];
        yield 'breaking' => ["feat(api)!: remove status endpoint\n\nWhy."];
        yield 'body and trailer' => ["fix: handle lost lock\n\nExplain why.\n\nCo-Authored-By: X <x@y.z>"];
        yield 'fixup' => ['fixup! feat(mutex): add redis implementation'];
        yield 'squash' => ['squash! docs: add readme'];
        yield 'amend' => ["amend! feat(mutex): add redis implementation\n\nfeat(mutex): add redis implementation\n\nBetter why.\n\nCo-Authored-By: X <x@y.z>"];
        yield 'merge' => ["Merge branch 'main'"];
        yield 'revert' => ['Revert "feat: add x"'];
        yield 'git comments' => ["feat: add x\n\nWhy.\n\n# Please enter the commit message\n# Lines starting with '#' are ignored"];
        yield 'ops' => ["ops: run quality checks in github actions\n\nWhy."];
        yield 'fixup ops' => ['fixup! ops: run quality checks in github actions'];
        yield 'project subject build toolchain' => ["build: set up docker environment and quality toolchain\n\nWhy."];
        yield 'project subject plan' => ["docs: add implementation plan\n\nWhy."];
        yield 'project subject docs' => ["docs: store only exception class for failed runs\n\nWhy."];
        yield 'project subject design' => ["docs: add scheduler and mutex design\n\nWhy."];
        yield 'project subject init' => ['chore: init'];
        yield 'fixup of a 70-character subject' => ['fixup! feat: ' . str_repeat('a', 64)];
        yield 'squash of a 70-character subject' => ['squash! feat: ' . str_repeat('a', 64)];
        yield 'amend of a 70-character subject' => ['amend! feat: ' . str_repeat('a', 64) . "\n\nfeat: " . str_repeat('a', 64) . "\n\nWhy."];
        yield 'fixup of a fixup' => ['fixup! fixup! feat: ' . str_repeat('a', 64)];
        yield 'body that looks like a trailer' => ["fix: add x\n\nNote: something"];
        yield 'body of a reference only' => ["fix: add x\n\nRefs: #12"];
        yield 'body of a closing reference' => ["fix: add x\n\nCloses #3"];
        yield 'project commit' => ["build: enforce conventional commit messages\n\nWhy.\n\nCo-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>\n"];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidMessages(): iterable
    {
        yield 'no type' => ['Add feature', 'type'];
        yield 'unknown type' => ['feature: add x', 'type'];
        yield 'uppercase description' => ['feat: Add x', 'lowercase'];
        yield 'trailing period' => ['feat: add x.', 'period'];
        yield 'too long' => ['feat: ' . str_repeat('a', 70), '72'];
        yield 'fixup of a too long subject' => ['fixup! feat: ' . str_repeat('a', 67), '72'];
        yield 'long scope' => ['feat(this-scope-is-way-too-long): x', 'scope'];
        yield 'ci type' => ['ci: x', 'type'];
        yield 'revert type' => ['revert: x', 'type'];
        yield 'bad scope characters' => ['feat(Mutex): x', 'scope'];
        yield 'no blank line' => ["feat: add x\nbody right after subject", 'blank line'];
        yield 'empty' => ['', 'empty'];
        yield 'no body' => ['feat: add x', 'body'];
        yield 'trailer-only body' => ["fix: x\n\nCo-Authored-By: A <a@b.c>", 'body'];
        yield 'trailer paragraphs only' => ["fix: x\n\nSigned-off-by: A <a@b.c>\n\nReviewed-by: B <b@c.d>\nAcked-by: C <c@d.e>", 'body'];
        yield 'lowercase trailer-only body' => ["fix: x\n\nco-authored-by: A <a@b.c>\ntested-by: B <b@c.d>", 'body'];
        yield 'comment-only body' => ["docs: add x\n\n# Please enter the commit message", 'body'];
        yield 'amend with invalid message' => ["amend! feat: add x\n\nfeat: Add x\n\nWhy.", 'lowercase'];
        yield 'amend without message' => ['amend! feat: add x', 'empty'];
        yield 'amend carrying a merge subject' => ["amend! feat: add x\n\nMerge branch 'x'", 'type'];
        yield 'amend carrying a revert subject' => ["amend! feat: add x\n\nRevert \"feat: add x\"", 'type'];
    }

    #[DataProvider('validMessages')]
    public function testAcceptsValidMessage(string $message): void
    {
        self::assertSame([], (new ConventionalCommitValidator())->validate($message));
    }

    #[DataProvider('invalidMessages')]
    public function testRejectsInvalidMessage(string $message, string $fragment): void
    {
        $violations = (new ConventionalCommitValidator())->validate($message);

        self::assertNotSame([], $violations);
        self::assertStringContainsString($fragment, implode("\n", $violations));
    }
}

<?php

declare(strict_types=1);

namespace Emorfiq\Tooling\CommitMessage;

final class ConventionalCommitValidator
{
    private const int MAX_SUBJECT_LENGTH = 72;

    private const string TRAILER_PATTERN = '/^(?:Co-Authored-By|Signed-off-by|Reviewed-by|Acked-by|Tested-by): \S/i';

    private const string SUBJECT_PATTERN = '/^(?:feat|fix|refactor|perf|style|test|docs|build|ops|chore)(?<scope>\([^)]*\))?!?: (?<description>.+)$/';

    /**
     * @return list<string>
     */
    public function validate(string $message): array
    {
        return $this->validateMessage($message, true);
    }

    /**
     * @return list<string>
     */
    private function validateMessage(string $message, bool $exemptMergeAndRevert): array
    {
        $lines = array_values(array_filter(
            explode("\n", str_replace("\r\n", "\n", rtrim($message))),
            static fn(string $line): bool => ! str_starts_with($line, '#'),
        ));

        if (trim(implode('', $lines)) === '') {
            return ['Commit message is empty.'];
        }

        $subject = $lines[0];

        if ($exemptMergeAndRevert && (str_starts_with($subject, 'Merge ') || str_starts_with($subject, 'Revert "'))) {
            return [];
        }

        // The body of an amend! commit replaces the target's message on autosquash, so it must be valid on its own.
        if (str_starts_with($subject, 'amend! ')) {
            // Git rewrites the target with this message, so a Merge or Revert subject here is no real merge or revert.
            return [...$this->validateSubjectLine($subject), ...$this->validateMessage(implode("\n", array_slice($lines, 2)), false)];
        }

        $violations = $this->validateSubjectLine($subject);

        if (isset($lines[1]) && trim($lines[1]) !== '') {
            $violations[] = 'Subject must be followed by a blank line before the body.';
        }

        if (preg_match('/^(?:fixup! |squash! |chore[(!:])/', $subject) !== 1 && ! $this->hasBody($lines)) {
            $violations[] = 'A body explaining why must follow the subject (only chore commits may omit it).';
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function validateSubjectLine(string $subject): array
    {
        // Autosquash drops the prefixes, so only the target's subject has to fit.
        $target = (string) preg_replace('/^(?:(?:fixup|squash|amend)! )+/', '', $subject);
        $violations = $this->validateSubject($target);

        if (strlen($target) > self::MAX_SUBJECT_LENGTH) {
            $violations[] = sprintf('Subject must be at most %d characters, got %d.', self::MAX_SUBJECT_LENGTH, strlen($target));
        }

        return $violations;
    }

    /**
     * Paragraphs made only of git trailers (Co-Authored-By, Signed-off-by, …) do not explain anything; lines such as
     * "Refs: #12" or "Note: …" are body text.
     *
     * @param list<string> $lines
     */
    private function hasBody(array $lines): bool
    {
        $paragraphs = preg_split('/\n\s*\n/', trim(implode("\n", array_slice($lines, 1))));

        foreach ($paragraphs === false ? [] : $paragraphs as $paragraph) {
            if (trim($paragraph) === '') {
                continue;
            }

            if (! array_all(explode("\n", trim($paragraph)), static fn(string $line): bool => preg_match(self::TRAILER_PATTERN, $line) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function validateSubject(string $subject): array
    {
        if (preg_match(self::SUBJECT_PATTERN, $subject, $matches) !== 1) {
            return ['Subject must follow "type(scope)!: description" with a known type (feat, fix, refactor, perf, style, test, docs, build, ops, chore).'];
        }

        $violations = [];

        if ($matches['scope'] !== '' && preg_match('/^\([a-z0-9 -]{1,20}\)$/', $matches['scope']) !== 1) {
            $violations[] = 'The scope must be 1-20 characters of lowercase letters, digits, spaces or hyphens.';
        }

        if (preg_match('/^\p{Lu}/u', $matches['description']) === 1) {
            $violations[] = 'Description must start with a lowercase letter.';
        }

        if (str_ends_with($matches['description'], '.')) {
            $violations[] = 'Description must not end with a period.';
        }

        return $violations;
    }
}

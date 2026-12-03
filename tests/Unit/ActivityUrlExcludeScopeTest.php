<?php
declare(strict_types=1);

namespace TaskBoard\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/helpers.php';

/**
 * Task #3 - the scope of the activity URL exclude rules.
 *
 * The scope rides the #235 storage shape the same way the #34 typed rows do:
 * parallel form arrays parsed into typed rules, validated before anything is
 * stored. Everything decision-shaped is pure here (parsing, defaulting,
 * validation); the end-to-end behaviour of the scoped silencing runs in
 * ActivityUrlExcludeTest against the real server.
 */
final class ActivityUrlExcludeScopeTest extends TestCase
{
    public function test_from_form_parses_the_scope_rows(): void
    {
        $rules = tb_activity_url_excludes_from_form([
            'type' => ['exact', 'regex'],
            'pattern' => ['/?page=badges', 'page=metrics'],
            'scope' => ['me', 'everyone'],
        ]);
        $this->assertSame([
            ['type' => 'exact', 'pattern' => '/?page=badges', 'scope' => 'me'],
            ['type' => 'regex', 'pattern' => 'page=metrics', 'scope' => 'everyone'],
        ], $rules);
    }

    public function test_from_form_defaults_a_missing_scope_to_everyone(): void
    {
        // The creator's verdict on #3: the default exclusion is for everyone.
        // A row with no scope field - a legacy-shaped save, a crafted post, a
        // shorter scope array - lands as Everyone, never as Me.
        $rules = tb_activity_url_excludes_from_form([
            'type' => ['exact', 'exact'],
            'pattern' => ['/?page=badges', '/?page=metrics'],
            'scope' => [],
        ]);
        $this->assertSame('everyone', $rules[0]['scope'], 'A missing scope row falls back to Everyone.');
        $this->assertSame('everyone', $rules[1]['scope'], 'Every scope-less row falls back to Everyone.');

        $rules = tb_activity_url_excludes_from_form([
            'type' => ['exact', 'exact'],
            'pattern' => ['/?page=badges', '/?page=metrics'],
            'scope' => ['me'],
        ]);
        $this->assertSame('me', $rules[0]['scope'], 'The posted scope wins when present.');
        $this->assertSame('everyone', $rules[1]['scope'], 'A short scope array pads with the default.');
    }

    public function test_from_form_still_drops_the_unused_slots(): void
    {
        // The #34 unused-slot convention is untouched: an empty pattern is a
        // dropped row, scope or no scope.
        $rules = tb_activity_url_excludes_from_form([
            'type' => ['exact', 'regex'],
            'pattern' => ['', 'page=metrics'],
            'scope' => ['me', 'everyone'],
        ]);
        $this->assertCount(1, $rules);
        $this->assertSame(['type' => 'regex', 'pattern' => 'page=metrics', 'scope' => 'everyone'], $rules[0]);
    }

    public function test_validator_accepts_the_scope_pair_and_rejects_the_rest(): void
    {
        $this->assertNull(tb_activity_url_excludes_validation_error([
            ['type' => 'exact', 'pattern' => '/x', 'scope' => 'me'],
            ['type' => 'regex', 'pattern' => '/x', 'scope' => 'everyone'],
        ]), 'The Me/Everyone pair passes.');

        $this->assertSame(
            'Every rule needs a scope of Me or Everyone.',
            tb_activity_url_excludes_validation_error([['type' => 'exact', 'pattern' => '/x', 'scope' => 'weird']]),
            'An unknown scope is named by the validator.'
        );
        $this->assertSame(
            'Every rule needs a scope of Me or Everyone.',
            tb_activity_url_excludes_validation_error([['type' => 'exact', 'pattern' => '/x']]),
            'A rule without a scope key is rejected too - the read path normalises before validating.'
        );
    }

    public function test_validator_keeps_its_pre_scope_messages(): void
    {
        // The #235 messages stay byte-identical: the scope check rides after
        // the type check, exactly like the pattern caps do.
        $this->assertSame(
            'Every rule needs a type of Exact or Regex.',
            tb_activity_url_excludes_validation_error([['type' => 'weird', 'pattern' => '/x', 'scope' => 'me']])
        );
        $this->assertSame(
            'A rule pattern cannot be empty.',
            tb_activity_url_excludes_validation_error([['type' => 'exact', 'pattern' => '', 'scope' => 'me']])
        );
    }
}

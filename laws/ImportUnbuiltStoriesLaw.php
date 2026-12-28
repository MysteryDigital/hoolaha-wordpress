<?php

declare(strict_types=1);

namespace Laws;

use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L04 rules for import stories the plugin does not implement yet: B8 (automatic import), B10 (SEO title and
 * description) and B11 (bulk import and date filter). Remove the skip below when they are built and write the
 * actions: with auto-import on and new articles upstream a tick must create drafts, never publish, never
 * overwrite and never import twice; SEO meta must follow the active SEO plugin; bulk import must obey the same
 * dedup and status rules as a single import.
 */
final class ImportUnbuiltStoriesLaw extends Law
{
    protected function given(): void
    {
        $this->markTestSkipped('Stories B8 (auto import), B10 (SEO title and description) and B11 (bulk import, date filter) are not built: src/Import has no cron job, no SEO meta and only a one-article import form.');
    }

    protected function actions(): array
    {
        return [$this->action('placeholder', ['n' => Gen::int(0, 1)], function (int $n): void {
            $this->assertSame($n, $n);
        })];
    }

    protected function check(): void
    {
        $this->assertTrue(true);
    }
}

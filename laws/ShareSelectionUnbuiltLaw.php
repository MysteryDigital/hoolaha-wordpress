<?php

declare(strict_types=1);

namespace Laws;

use Lexlegis\Law;

/**
 * L09, the part that is not built yet: C8 preview, C9 categories and post type settings, C10 approval,
 * C11 image, C12 share time. Remove the skip when a story is built and write its rules here:
 *
 * - C9: the post types and categories the admin chose are shared, exactly, and no others.
 * - C10: with approval required nothing is submitted until it is approved.
 * - C11: a chosen image belongs to the post (attached to it or its featured image).
 * - C12: a share time is never in the past and the job never runs before it.
 */
final class ShareSelectionUnbuiltLaw extends Law
{
    protected function given(): void
    {
        $this->markTestSkipped('Stories C8 preview, C9 categories and types, C10 approval, C11 image and C12 share time are not built: src/Share has no setting, field or code path for them.');
    }

    protected function actions(): array
    {
        return [$this->action('nothing_yet', [], function (): void {
        })];
    }

    protected function check(): void
    {
        $this->assertTrue(true);
    }
}

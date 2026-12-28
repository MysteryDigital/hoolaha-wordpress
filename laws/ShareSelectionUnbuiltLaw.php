<?php

declare(strict_types=1);

namespace Laws;

use Lexlegis\Law;

/**
 * L09, the part that stays blocked: C11, a chosen image goes with the social post. The Hoolaha publish API takes
 * text only (doc/design/hoolaha-api-contract.md), so the plugin cannot send an image. C8, C9, C10 and C12 are
 * built: ShareSelectionLaw holds their rules. When the API accepts an image, remove the skip and write:
 *
 * - C11: a chosen image belongs to the post (attached to it or its featured image), and no other image is sent.
 */
final class ShareSelectionUnbuiltLaw extends Law
{
    protected function given(): void
    {
        $this->markTestSkipped('Story C11 is blocked: the Hoolaha publish API accepts text only (POST /api/publish/v1/posts has brandId, text, platforms and language, no media), so the plugin cannot send a chosen image.');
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

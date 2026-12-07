<?php

namespace App\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR codes drawn on the DMS server as inline SVG. Used for authenticator (TOTP) set-up: the otpauth URI holds the MFA
 * secret, so it must never be sent to an online QR service.
 */
final class QrCode
{
    public static function svg(string $data, int $size = 220): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd());
        $svg = (new Writer($renderer))->writeString($data);

        // Inline in a page: drop the XML declaration and give the image a name for screen readers.
        $svg = (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);

        return (string) preg_replace('/^<svg\b/', '<svg role="img" aria-label="QR code"', $svg);
    }
}

<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Presentation\TwoFactor;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * QR code for the 2FA setup page, as inline SVG.
 */
final class TotpQrCode
{
    public static function svg(string $email, string $secretBase32): string
    {
        // endroid/qr-code v6 dropped the fluent Builder::create() in favor
        // of named constructor args — every option is passed up front.
        $builder = new Builder(
            writer: new SvgWriter(),
            data: self::otpauthUrl($email, $secretBase32),
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 220,
            margin: 8,
        );

        return $builder->build()->getString();
    }

    /**
     * Builds the otpauth:// URI that authenticator apps consume. We
     * synthesize it directly rather than asking the TotpAuthenticator
     * service so the candidate secret stays in the session only — the
     * User entity never sees it until the user proves they can read it
     * back from their phone.
     *
     * Parameters mirror config/packages/scheb_2fa.yaml so the QR-issued
     * configuration matches what the TOTP configuration validates
     * against on login.
     */
    public static function otpauthUrl(string $email, string $secretBase32): string
    {
        return \sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            rawurlencode('LeaveFlow'),
            rawurlencode($email),
            $secretBase32,
            rawurlencode('LeaveFlow'),
        );
    }
}

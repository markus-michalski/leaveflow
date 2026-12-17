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

namespace App\Presentation\Upload;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Stores the company logo under public/uploads/company/. Paths handed in and
 * out are relative to public/, as stored on the Company entity.
 */
final readonly class CompanyLogoStorage
{
    private const string RELATIVE_DIR = 'uploads/company';

    public function __construct(
        private SluggerInterface $slugger,
        #[Autowire('%kernel.project_dir%/public')]
        private string $publicDir,
    ) {
    }

    /**
     * Sluggified-then-randomized filename, so multiple uploads don't
     * overwrite each other and the URL is cache-friendly.
     */
    public function store(UploadedFile $file): string
    {
        $original = pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME);
        $safe = $this->slugger->slug($original)->lower()->toString();
        $extension = $file->guessExtension() ?? $file->getClientOriginalExtension();
        $filename = \sprintf('%s-%s.%s', $safe, bin2hex(random_bytes(6)), $extension);

        $absoluteDir = $this->publicDir.'/'.self::RELATIVE_DIR;
        (new Filesystem())->mkdir($absoluteDir, 0o755);

        $file->move($absoluteDir, $filename);

        return self::RELATIVE_DIR.'/'.$filename;
    }

    /**
     * Best-effort delete of a previously uploaded logo. Silent on missing
     * files so a manual filesystem cleanup doesn't error here.
     */
    public function remove(?string $relativePath): void
    {
        if (null === $relativePath || '' === $relativePath) {
            return;
        }
        $absolute = $this->publicDir.'/'.$relativePath;
        if (is_file($absolute)) {
            (new Filesystem())->remove($absolute);
        }
    }
}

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

namespace App\Tests\Unit\Presentation\Upload;

use App\Presentation\Upload\CompanyLogoStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\AsciiSlugger;

final class CompanyLogoStorageTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $publicDir;

    protected function setUp(): void
    {
        $this->publicDir = sys_get_temp_dir().'/leaveflow-logo-'.bin2hex(random_bytes(4));
        mkdir($this->publicDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->publicDir);
    }

    #[Test]
    public function storeMovesTheUploadToASluggedRandomisedName(): void
    {
        $storage = new CompanyLogoStorage(new AsciiSlugger(), $this->publicDir);

        $path = $storage->store($this->upload('Mein Logo ÄÖ.png'));

        self::assertMatchesRegularExpression('#^uploads/company/mein-logo-ao-[0-9a-f]{12}\.png$#', $path);
        self::assertFileExists($this->publicDir.'/'.$path);
    }

    #[Test]
    public function twoUploadsOfTheSameNameDoNotOverwriteEachOther(): void
    {
        $storage = new CompanyLogoStorage(new AsciiSlugger(), $this->publicDir);

        $first = $storage->store($this->upload('logo.png'));
        $second = $storage->store($this->upload('logo.png'));

        self::assertNotSame($first, $second);
        self::assertFileExists($this->publicDir.'/'.$first);
        self::assertFileExists($this->publicDir.'/'.$second);
    }

    #[Test]
    public function removeDeletesTheStoredFileAndIgnoresMissingOnes(): void
    {
        $storage = new CompanyLogoStorage(new AsciiSlugger(), $this->publicDir);
        $path = $storage->store($this->upload('logo.png'));

        $storage->remove($path);
        $storage->remove($path);
        $storage->remove(null);
        $storage->remove('');

        self::assertFileDoesNotExist($this->publicDir.'/'.$path);
    }

    private function upload(string $clientName): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'logo');
        self::assertIsString($tmp);
        file_put_contents($tmp, base64_decode(self::PNG, true));

        return new UploadedFile($tmp, $clientName, 'image/png', null, true);
    }
}

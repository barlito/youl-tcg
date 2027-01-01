<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CardImageControllerTest extends WebTestCase
{
    use JwtAuthTrait;

    private KernelBrowser $client;

    private string $uploadsDir;

    private string $imageName;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->authenticateClient($this->client);
        $uploadsDir = self::getContainer()->getParameter('app.uploads_dir');
        \assert(\is_string($uploadsDir));
        $this->uploadsDir = $uploadsDir;
        $this->imageName = uniqid('variant-', true) . '.png';
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove([
            $this->uploadsDir . '/cards/' . $this->imageName,
            $this->variantPath('thumb'),
            $this->variantPath('full'),
        ]);
        parent::tearDown();
    }

    #[DataProvider('provideVariants')]
    public function testVariantIsResizedStoredAndCacheable(string $variant, int $expectedWidth): void
    {
        $this->writeOriginal(1500, 2100);

        $this->client->request('GET', $this->url($variant));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $size = getimagesize($this->variantPath($variant));
        $this->assertNotFalse($size);
        $this->assertSame($expectedWidth, $size[0]);
        $this->assertEqualsWithDelta($expectedWidth * 1.4, $size[1], 1);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideVariants(): iterable
    {
        yield 'thumbnail' => ['thumb', 240];
        yield 'interactive card' => ['full', 1024];
    }

    public function testSmallOriginalIsNotEnlargedAndKeepsItsTransparency(): void
    {
        $this->writeOriginal(100, 140);

        $this->client->request('GET', $this->url('thumb'));

        self::assertResponseIsSuccessful();
        $image = imagecreatefromwebp($this->variantPath('thumb'));
        $this->assertNotFalse($image);
        $this->assertSame(100, imagesx($image));
        $this->assertSame(127, imagecolorsforindex($image, (int) imagecolorat($image, 0, 0))['alpha']);
    }

    public function testUnreadableOriginalFallsBackToTheUploadedFile(): void
    {
        new Filesystem()->dumpFile($this->uploadsDir . '/cards/' . $this->imageName, 'not an image');

        $this->client->request('GET', $this->url('thumb'));

        self::assertResponseRedirects('/uploads/cards/' . $this->imageName);
        $this->assertFileDoesNotExist($this->variantPath('thumb'));
    }

    public function testUnknownImageOrVariantIsNotFound(): void
    {
        $this->client->request('GET', $this->url('thumb'));
        self::assertResponseStatusCodeSame(404);

        $this->writeOriginal(100, 140);
        $this->client->request('GET', $this->url('huge'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private function writeOriginal(int $width, int $height): void
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        new Filesystem()->mkdir($this->uploadsDir . '/cards');
        imagepng($image, $this->uploadsDir . '/cards/' . $this->imageName);
    }

    private function url(string $variant): string
    {
        return \sprintf('/uploads/variants/%s/%s.webp', $variant, $this->imageName);
    }

    private function variantPath(string $variant): string
    {
        return \sprintf('%s/variants/%s/%s.webp', $this->uploadsDir, $variant, $this->imageName);
    }
}

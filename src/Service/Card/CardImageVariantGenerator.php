<?php

declare(strict_types=1);

namespace App\Service\Card;

use App\Enum\Card\CardImageVariantEnum;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes the resized WebP variants of the card artworks next to the originals.
 */
final readonly class CardImageVariantGenerator
{
    public function __construct(
        #[Autowire(param: 'app.uploads_dir')]
        private string $uploadsDir,
        private Filesystem $filesystem,
    ) {
    }

    public function hasOriginal(string $imageName): bool
    {
        return is_file($this->originalPath($imageName));
    }

    /**
     * @return string|null path of the variant, null when the original cannot be converted
     */
    public function generate(string $imageName, CardImageVariantEnum $variant): ?string
    {
        $target = \sprintf('%s/variants/%s/%s.webp', $this->uploadsDir, $variant->value, $imageName);
        if (is_file($target)) {
            return $target;
        }

        $webp = $this->convert($this->originalPath($imageName), $variant);
        if (null === $webp) {
            return null;
        }

        // atomic (temp file + rename): Caddy may already be serving this path
        $this->filesystem->dumpFile($target, $webp);

        return $target;
    }

    private function convert(string $source, CardImageVariantEnum $variant): ?string
    {
        $content = file_get_contents($source);
        $image = false === $content ? false : @imagecreatefromstring($content);
        if (false === $image) {
            return null;
        }

        imagepalettetotruecolor($image);

        if (imagesx($image) > $variant->maxWidth()) {
            $image = imagescale($image, $variant->maxWidth(), -1, \IMG_BICUBIC);
            if (false === $image) {
                return null;
            }
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        $converted = imagewebp($image, null, $variant->quality());
        $webp = ob_get_clean();

        return $converted && \is_string($webp) && '' !== $webp ? $webp : null;
    }

    private function originalPath(string $imageName): string
    {
        return $this->uploadsDir . '/cards/' . $imageName;
    }
}

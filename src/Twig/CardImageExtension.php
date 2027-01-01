<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Card;
use App\Enum\Card\CardImageVariantEnum;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

final readonly class CardImageExtension
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsTwigFunction(name: 'card_image')]
    public function cardImage(Card $card, string $variant): ?string
    {
        $imageName = $card->getImageName();
        if (null === $imageName || '' === $imageName) {
            return null;
        }

        return $this->urlGenerator->generate('card_image', [
            'variant' => CardImageVariantEnum::from($variant)->value,
            'imageName' => $imageName,
        ]);
    }
}

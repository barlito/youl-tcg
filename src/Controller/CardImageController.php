<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\Card\CardImageVariantEnum;
use App\Service\Card\CardImageVariantGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Only reached while the variant file does not exist: Caddy serves it afterwards.
 */
final class CardImageController extends AbstractController
{
    public function __construct(
        private readonly CardImageVariantGenerator $generator,
    ) {
    }

    #[Route('/uploads/variants/{variant}/{imageName}.webp', name: 'card_image', requirements: ['imageName' => '[^/]+'], methods: ['GET'])]
    public function __invoke(CardImageVariantEnum $variant, string $imageName): Response
    {
        if (!$this->generator->hasOriginal($imageName)) {
            throw $this->createNotFoundException();
        }

        $path = $this->generator->generate($imageName, $variant);
        if (null === $path) {
            return $this->redirect('/uploads/cards/' . rawurlencode($imageName));
        }

        return $this->file($path, disposition: ResponseHeaderBag::DISPOSITION_INLINE)
            ->setPublic()
            ->setMaxAge(31_536_000)
            ->setImmutable()
        ;
    }
}

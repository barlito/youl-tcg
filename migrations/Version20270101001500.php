<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101001500 extends AbstractMigration
{
    // integer factors only, so that down() restores the exact weights
    private const array WEIGHT_FACTORS = ['common' => 2, 'uncommon' => 3, 'rare' => 5, 'legendary' => 8];
    private const int HOLO_FACTOR = 2;
    private const int UNIQUE_FACTOR = 3;

    public function getDescription(): string
    {
        return 'More generous boosters: higher uncommon, rare, legendary, holo and one-of-one rates';
    }

    public function up(Schema $schema): void
    {
        $this->updateSlots(static function (array $slot): array {
            foreach ($slot['rarities'] as $rarity => $weight) {
                $slot['rarities'][$rarity] = $weight * self::WEIGHT_FACTORS[$rarity];
            }
            $slot['holoChance'] = min(100, $slot['holoChance'] * self::HOLO_FACTOR);
            if (isset($slot['uniqueChance'])) {
                $slot['uniqueChance'] = min(10_000, $slot['uniqueChance'] * self::UNIQUE_FACTOR);
            }

            return $slot;
        });
    }

    public function down(Schema $schema): void
    {
        $this->updateSlots(static function (array $slot): array {
            foreach ($slot['rarities'] as $rarity => $weight) {
                $slot['rarities'][$rarity] = max(1, intdiv($weight, self::WEIGHT_FACTORS[$rarity]));
            }
            $slot['holoChance'] = intdiv($slot['holoChance'], self::HOLO_FACTOR);
            if (isset($slot['uniqueChance'])) {
                $slot['uniqueChance'] = intdiv($slot['uniqueChance'], self::UNIQUE_FACTOR);
            }

            return $slot;
        });
    }

    /**
     * @param \Closure(array{rarities: array<string, int>, holoChance: int, uniqueChance?: int}): array{rarities: array<string, int>, holoChance: int, uniqueChance?: int} $transform
     */
    private function updateSlots(\Closure $transform): void
    {
        /** @var list<array{id: string, rarity_rates: string}> $boosters */
        $boosters = $this->connection->fetchAllAssociative('SELECT id, rarity_rates FROM booster');

        foreach ($boosters as $booster) {
            /** @var list<array{rarities: array<string, int>, holoChance: int, uniqueChance?: int}> $slots */
            $slots = json_decode($booster['rarity_rates'], true, flags: \JSON_THROW_ON_ERROR);

            $this->addSql('UPDATE booster SET rarity_rates = ? WHERE id = ?', [
                json_encode(array_map($transform, $slots), \JSON_THROW_ON_ERROR),
                $booster['id'],
            ]);
        }
    }
}

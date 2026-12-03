<?php

declare(strict_types=1);

namespace App\Entity\Purchase;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_purchase_file_deletion_available', columns: ['available_at', 'id'])]
class PurchaseFileDeletion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $availableAt;

    public function __construct(
        #[ORM\Column(length: 255)]
        private string $storageKey,
    ) {
        $this->availableAt = new \DateTimeImmutable();
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function retryLater(): void
    {
        $this->availableAt = new \DateTimeImmutable('+1 minute');
    }
}

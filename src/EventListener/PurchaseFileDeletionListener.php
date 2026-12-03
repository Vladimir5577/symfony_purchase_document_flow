<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Purchase\PurchaseFileDeletion;
use App\Entity\Purchase\PurchaseRequestFile;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class PurchaseFileDeletionListener
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $em = $event->getObjectManager();
        $changes = $em->getUnitOfWork();

        foreach ($changes->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof PurchaseRequestFile) {
                $deletion = new PurchaseFileDeletion($entity->getStorageKey());
                $em->persist($deletion);
                $changes->computeChangeSet($em->getClassMetadata(PurchaseFileDeletion::class), $deletion);
            }
        }
    }
}

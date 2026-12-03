<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Purchase\PurchaseFileDeletion;
use App\Service\Purchase\PurchaseFileStorageService;
use Aws\S3\Exception\S3Exception;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:purchase:clean-files', description: 'Удаляет объекты MinIO по зафиксированным удалениям вложений')]
final class CleanPurchaseFilesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PurchaseFileStorageService $storage,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('watch', null, InputOption::VALUE_NONE, 'Ожидать новые задания');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        while (true) {
            $processed = $this->em->wrapInTransaction(function (): bool {
                $deletion = $this->em->createQueryBuilder()
                    ->select('d')->from(PurchaseFileDeletion::class, 'd')
                    ->where('d.availableAt <= :now')->setParameter('now', new \DateTimeImmutable())
                    ->orderBy('d.availableAt', 'ASC')->addOrderBy('d.id', 'ASC')
                    ->setMaxResults(1)->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)
                    ->getOneOrNullResult();
                if ($deletion === null) {
                    return false;
                }

                try {
                    $this->storage->deleteObject($deletion->getStorageKey());
                    $this->em->remove($deletion);
                } catch (S3Exception $e) {
                    $deletion->retryLater();
                    $this->logger->warning('MinIO cleanup deferred', [
                        'key' => $deletion->getStorageKey(), 'exception' => $e,
                    ]);
                }

                return true;
            });
            $this->em->clear();
            if (!$processed) {
                if (!$input->getOption('watch')) {
                    return Command::SUCCESS;
                }
                sleep(5);
            }
        }
    }
}

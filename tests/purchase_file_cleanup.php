<?php

declare(strict_types=1);

use App\Command\CleanPurchaseFilesCommand;
use App\Entity\Purchase\PurchaseRequest;
use App\Entity\Purchase\PurchaseRequestFile;
use App\Kernel;
use App\Service\Purchase\PurchaseFileStorageService;
use Aws\Command;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->loadEnv(dirname(__DIR__).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();
$db = $em->getConnection();
$schema = 'cleanup_test_'.bin2hex(random_bytes(6));
$db->executeStatement('CREATE SCHEMA '.$schema);
try {
    $db->executeStatement('SET search_path TO '.$schema);
    (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

    $purchase = (new PurchaseRequest())->setOrganizationId(1)->setTitle('Проверка');
    foreach (['one', 'two'] as $key) {
        $file = (new PurchaseRequestFile())->setStorageKey($key)->setOriginalName($key);
        $purchase->addFile($file);
    }
    $em->persist($purchase);
    $em->flush();
    $id = $purchase->getId();
    $db->beginTransaction();
    $em->remove($file);
    $em->flush();
    $db->rollBack();
    $em->clear();

    $count = static fn (): int => (int) $db->fetchOne('SELECT COUNT(*) FROM purchase_file_deletion');
    if ($count() !== 0 || (int) $db->fetchOne('SELECT COUNT(*) FROM purchase_request_file') !== 2) {
        throw new RuntimeException('Откат должен сохранить оба файла и пустую очередь');
    }

    $em->remove($em->find(PurchaseRequest::class, $id));
    $em->flush();
    if ($count() !== 2 || (int) $db->fetchOne('SELECT COUNT(*) FROM purchase_request_file') !== 0) {
        throw new RuntimeException('Удаление заявки должно поставить оба файла в очередь');
    }

    $mock = new MockHandler();
    $mock->append(new S3Exception('unavailable', new Command('DeleteObject')), new Result(), new Result());
    $s3 = new S3Client([
        'region' => 'us-east-1', 'version' => 'latest', 'retries' => 0,
        'credentials' => ['key' => 'test', 'secret' => 'test'], 'handler' => $mock,
    ]);
    $worker = new CommandTester(new CleanPurchaseFilesCommand($em, new PurchaseFileStorageService($s3, 'test'), new NullLogger()));
    $worker->execute([]);
    if ($count() !== 1 || $mock->count() !== 1) {
        throw new RuntimeException('Сбой одного объекта должен оставить только его задание');
    }
    $key = $db->fetchOne('SELECT storage_key FROM purchase_file_deletion');
    $db->executeStatement("UPDATE purchase_file_deletion SET available_at = CURRENT_TIMESTAMP - INTERVAL '1 minute'");
    $worker->execute([]);
    if ($count() !== 0 || $mock->getLastCommand()['Key'] !== $key) {
        throw new RuntimeException('Повтор должен удалить объект по сохранённому ключу');
    }
    $single = (new PurchaseRequestFile())->setStorageKey('single')->setOriginalName('single');
    $em->persist($single);
    $em->flush();
    $em->remove($single);
    $em->flush();
    $mock->append(new Result());
    $worker->execute([]);
    if ($count() !== 0 || $mock->getLastCommand()['Key'] !== 'single') {
        throw new RuntimeException('Удаление отдельного вложения должно очистить его объект');
    }
    echo "Single deletion, rollback, cascade and MinIO retry passed\n";
} finally {
    $db->executeStatement('SET search_path TO public');
    $db->executeStatement('DROP SCHEMA '.$schema.' CASCADE');
    $kernel->shutdown();
}

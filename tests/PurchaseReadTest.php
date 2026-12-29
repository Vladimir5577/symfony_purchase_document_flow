<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Purchase\PurchaseRequest;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\BackupGlobals;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Request;

#[BackupGlobals(true)]
final class PurchaseReadTest extends WebTestCase
{
    public function testDecisionCountAndList(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $_ENV['JWT_PUBLIC_KEY'] = openssl_pkey_get_details($key)['key'];
        $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $http = new MockHttpClient(static function (string $method, string $url): JsonMockResponse {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/users')) {
                return new JsonMockResponse(['users' => []]);
            }

            $organizations = [];
            foreach (explode(',', $query['ids']) as $id) {
                $organizations[] = ['id' => (int) $id, 'name' => 'Org'.$id, 'parent_id' => [1 => 3, 2 => 4, 3 => 1][$id] ?? null];
            }

            return new JsonMockResponse(['organizations' => $organizations]);
        });
        $container->set('http_client', $http);
        $em = $container->get('doctrine')->getManager();
        $db = $em->getConnection();
        self::assertTrue($db->getParams()['memory'] ?? false);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $db->getNativeConnection()->exec(<<<'SQL'
            INSERT INTO purchase_category (id, name) VALUES (1, 'Stationery');
            INSERT INTO purchase_approver (id, user_id, position) VALUES (1, 6, 1);
            INSERT INTO purchase_approver_role (role_code, approver_id) VALUES ('LEGAL', 1);
            INSERT INTO purchase_request (id, organization_id, created_by_id, title, category_id, status, created_at, updated_at) VALUES
                (1, 1, 7, 'One', 1, 'ON_APPROVAL', '2025-02-01', '2025-02-01'),
                (2, 2, 8, 'Two', NULL, 'APPROVED', '2025-01-01', '2025-01-01'),
                (3, 2, 8, 'Three', NULL, 'REJECTED', '2024-01-01', '2024-01-01');
            INSERT INTO purchase_request_item (purchase_request_id, name, quantity, unit, estimated_price, position, approved_quantity, excluded, in_stock) VALUES
                (1, 'A', 3, 'pc', 10.01, 1, 0.5, 0, 0),
                (1, 'B', 2, 'pc', 20, 2, NULL, 1, 0),
                (1, 'C', 2, 'pc', 20, 3, NULL, 0, 1);
            INSERT INTO purchase_approval_stage (id, purchase_request_id, position, purpose, status, created_at) VALUES
                (1, 1, 1, 'SIGN_OFF', 'ACTIVE', '2025-02-01'),
                (2, 2, 1, 'SIGN_OFF', 'ACTIVE', '2025-01-01'),
                (3, 3, 1, 'SIGN_OFF', 'ACTIVE', '2024-01-01');
            INSERT INTO purchase_approval_task (stage_id, position, assignment_type, assignee_user_id, created_at) VALUES
                (1, 1, 'USER', 7, '2025-02-01'), (1, 2, 'AUTHOR', NULL, '2025-02-01'),
                (2, 1, 'USER', 8, '2025-01-01'), (3, 1, 'USER', 7, '2024-01-01');
            INSERT INTO purchase_approval_task (stage_id, position, assignment_type, role_code, created_at)
                VALUES (2, 2, 'ROLE', 'LEGAL', '2025-01-01');
            SQL);
        $get = static function (string $path, int $id, int $status = 200) use ($kernel, $key): array {
            $encode = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $token = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode([
                'username' => 'test'.$id, 'id' => $id, 'roles' => [$id === 1 ? 'ROLE_ADMIN' : 'ROLE_USER'],
                'iat' => time(), 'exp' => time() + 600,
            ], JSON_THROW_ON_ERROR));
            openssl_sign($token, $signature, $key, OPENSSL_ALGO_SHA256);
            $request = Request::create('/spa/api/purchase/purchases'.$path, server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token.'.'.$encode($signature),
            ]);
            $response = $kernel->handle($request, catch: false);
            self::assertSame($status, $response->getStatusCode());

            return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };

        $count = '/decision-required/count';
        self::assertSame(401, $kernel->handle(Request::create('/spa/api/purchase/purchases'.$count))->getStatusCode());
        foreach ([1 => 2, 6 => 1, 7 => 1, 9 => 0] as $id => $expected) {
            self::assertSame(['total' => $expected], $get($count, $id));
        }
        self::assertSame(0, $http->getRequestsCount());
        $index = '/decision-required/index';
        $window = '/decision-required?ids=';
        foreach ([$index, $window.'1'] as $path) {
            self::assertSame(401, $kernel->handle(Request::create('/spa/api/purchase/purchases'.$path))->getStatusCode());
        }
        foreach (['', '0', '-1', '2x', '1,,3', '1,2,3,4,5,6', '2147483648'] as $invalid) {
            $get($window.$invalid, 1, 400);
        }
        self::assertSame(['items' => [], 'total' => 0], $get($index, 9));
        self::assertSame(0, $http->getRequestsCount());
        $page = $get('?page_size=2', 1);
        self::assertSame([1, 2], array_column($page['items'], 'id'));
        self::assertSame(3, $page['pagination']['total_items']);
        self::assertSame(5.01, $page['items'][0]['totalAmount']);
        self::assertSame('Stationery', $page['items'][0]['category']['name']);
        self::assertSame('Org3 / Org1', $page['items'][0]['organization']['path']);
        self::assertSame('Org4 / Org2', $page['items'][1]['organization']['path']);
        self::assertSame(3, $http->getRequestsCount());
        self::assertSame(0, $page['items'][1]['itemsCount']);
        self::assertFalse($page['items'][1]['allExcluded']);
        self::assertNull($page['items'][1]['category']);
        self::assertCount(1, $page['items'][0]['stages']);
        foreach ($em->getUnitOfWork()->getIdentityMap()[PurchaseRequest::class] as $purchase) {
            self::assertTrue($purchase->getItems()->isInitialized());
            self::assertFalse($purchase->getFiles()->isInitialized());
        }
        $last = $get('?page=2&page_size=2', 1);
        self::assertSame([3], array_column($last['items'], 'id'));
        self::assertSame(2, $last['pagination']['total_pages']);
        $pastEnd = $get('?page=3&page_size=2', 1);
        self::assertSame([], $pastEnd['items']);
        self::assertSame(['current_page' => 3, 'items_per_page' => 2, 'total_items' => 3, 'total_pages' => 2], $pastEnd['pagination']);
        $empty = $get('?page=0&page_size=101', 9);
        self::assertSame([], $empty['items']);
        self::assertSame(['current_page' => 1, 'items_per_page' => 100, 'total_items' => 0, 'total_pages' => 0], $empty['pagination']);
        $boundary = $get('?page=4&page_size=0', 1);
        self::assertSame([], $boundary['items']);
        self::assertSame(['current_page' => 4, 'items_per_page' => 1, 'total_items' => 3, 'total_pages' => 3], $boundary['pagination']);
        self::assertSame([['id' => 2, 'pay' => false], ['id' => 1, 'pay' => false]], $get($index, 1)['items']);
        self::assertSame(1, $get('/decision-required', 7)['total']);
        foreach ([1, 6, 7, 8, 9] as $id) {
            $full = $get('/decision-required', $id);
            self::assertSame($full, $get($window.'1,2,1,3,99', $id));
            $compact = $get($index, $id);
            self::assertSame(array_column($full['items'], 'id'), array_column($compact['items'], 'id'));
            self::assertSame($full['items'], $compact['cards'] ?? []);
        }
        $db->getNativeConnection()->exec(<<<'SQL'
            INSERT INTO purchase_approver (id, user_id, position) VALUES (2, 5, 2);
            INSERT INTO purchase_approver_role (role_code, approver_id) VALUES ('DIRECTOR', 2);
            INSERT INTO purchase_approval_stage (id, purchase_request_id, position, purpose, status, created_at) VALUES
                (4, 1, 2, 'SIGN_OFF', 'SKIPPED', '2025-02-01'),
                (5, 1, 3, 'PAYMENT', 'PENDING', '2025-02-01');
            INSERT INTO purchase_approval_task (stage_id, position, assignment_type, role_code, role_name, created_at)
                VALUES (1, 3, 'ROLE', 'DIRECTOR', 'Director', '2025-02-01');
            SQL);
        $em->clear();
        self::assertSame([['id' => 1, 'pay' => true]], $get($index, 5)['items']);
        self::assertFalse($get($index, 1)['items'][1]['pay']);
        $director = $get($window.'1,2', 5);
        self::assertSame(1, $director['total']);
        self::assertSame($director['items'][0]['stages'][0]['tasks'][2]['id'], $director['items'][0]['actions']['activeTaskId']);
        $db->executeStatement("UPDATE purchase_approval_stage SET status = 'PENDING' WHERE id = 4");
        $em->clear();
        self::assertFalse($get($index, 5)['items'][0]['pay']);
        $db->executeStatement('UPDATE purchase_approval_task SET assignee_user_id = 12 WHERE stage_id = 2 AND position = 1');
        self::assertSame([], $get($window.'2', 8)['items']);
        self::assertSame([2], array_column($get($index, 12)['items'], 'id'));
        $db->executeStatement("UPDATE purchase_approval_task SET decision = 'APPROVED' WHERE stage_id = 1");
        self::assertSame([], $get($window.'1', 5)['items']);
        self::assertSame(['total' => 0], $get($count, 7));
        self::assertSame(['total' => 1], $get($count, 1));
        $db->executeStatement("UPDATE purchase_approval_stage SET status = 'COMPLETED' WHERE id = 2");
        self::assertSame(['total' => 0], $get($count, 6));
    }
}

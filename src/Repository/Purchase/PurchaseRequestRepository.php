<?php

namespace App\Repository\Purchase;

use App\Entity\Purchase\PurchaseApprovalStage;
use App\Entity\Purchase\PurchaseRequest;
use App\Entity\Purchase\PurchaseRouteTemplate;
use App\Enum\Purchase\PurchaseProgressStatus;
use App\Enum\Purchase\PurchaseRoleCode;
use App\Enum\Purchase\PurchaseStagePurpose;
use App\Enum\Purchase\PurchaseStageStatus;
use App\Enum\Purchase\PurchaseStatus;
use App\Enum\Purchase\PurchaseTaskAssignment;
use App\Enum\Purchase\PurchaseTaskDecision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PurchaseRequest>
 */
class PurchaseRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PurchaseRequest::class);
    }

    /**
     * Заявки, которые ссылаются на заготовку: назначенный маршрут или уже собранный снимок.
     *
     * @return list<PurchaseRequest>
     */
    public function findUsingTemplate(PurchaseRouteTemplate $template): array
    {
        return $this->createQueryBuilder('p')
            ->leftJoin('p.files', 'f')->addSelect('f')
            ->andWhere('p.routeTemplate = :template OR p.appliedRouteTemplate = :template')
            ->setParameter('template', $template)
            ->getQuery()
            ->getResult();
    }

    /**
     * Inbox: заявки, где сейчас очередь этого человека — любой этап, не только разбор.
     *
     * Зеркало PurchaseAccess::findMyActiveTask: заявка в маршруте, этап ACTIVE,
     * на нём нерешённая задача, адресованная лично, ролью или как автору.
     * Гейта по роли модуля нет — пусто, если решать нечего.
     *
     * @param list<string> $roleCodes роли модуля, выданные пользователю
     * @return list<PurchaseRequest>
     */
    public function findDecisionRequired(?int $userId, array $roleCodes, ?array $ids): array
    {
        $qb = $this->decisionRequiredForQuery($userId, $roleCodes);
        if ($ids !== null) {
            $qb->andWhere('p.id IN (:ids)')->setParameter('ids', $ids);
        }

        $items = $qb->leftJoin('p.category', 'category')->addSelect('category')->getQuery()->getResult();
        foreach (array_chunk($items, 500) as $batch) {
            $this->warmUpListItems($batch);
            $this->createQueryBuilder('pr')
                ->leftJoin('pr.files', 'f')->addSelect('f')
                ->leftJoin('f.contract', 'owner')->addSelect('owner')
                ->andWhere('pr.id IN (:ids)')
                ->setParameter('ids', $batch)
                ->getQuery()->getResult();
            $this->createQueryBuilder('pr')
                ->leftJoin('pr.contractLinks', 'link')->addSelect('link')
                ->leftJoin('link.contract', 'c')->addSelect('c')
                ->leftJoin('c.files', 'cf')->addSelect('cf')
                ->andWhere('pr.id IN (:ids)')
                ->setParameter('ids', $batch)
                ->getQuery()->getResult();
        }

        return $items;
    }

    public function decisionIndex(?int $userId, array $roleCodes): array
    {
        $rows = $this->decisionRequiredForQuery($userId, $roleCodes)
            ->distinct(false)
            ->select('p.id AS id', 'CASE WHEN earlier.id IS NULL AND s.purpose = :signOff
                AND t.roleCode = :director AND t.roleName IS NOT NULL AND following.purpose = :payment
                THEN 1 ELSE 0 END AS pay')
            ->leftJoin('p.stages', 'earlier', 'WITH', 'earlier.status = :active AND (earlier.position < s.position OR (earlier.position = s.position AND earlier.id < s.id))')
            ->leftJoin('p.stages', 'following', 'WITH', 'following.position > s.position AND following.status <> :skipped AND t.roleCode = :director')
            ->setParameter('signOff', PurchaseStagePurpose::SIGN_OFF)
            ->setParameter('director', PurchaseRoleCode::DIRECTOR)
            ->setParameter('payment', PurchaseStagePurpose::PAYMENT)
            ->setParameter('skipped', PurchaseStageStatus::SKIPPED)
            ->addOrderBy('s.position')->addOrderBy('s.id')
            ->addOrderBy('t.position')->addOrderBy('t.id')
            ->addOrderBy('following.position')->addOrderBy('following.id')
            ->getQuery()->getArrayResult();

        $items = [];
        foreach ($rows as $row) {
            $items[$row['id']] ??= ['id' => $row['id'], 'pay' => (bool) $row['pay']];
        }

        return array_values($items);
    }

    public function countDecisionRequired(?int $userId, array $roleCodes): int
    {
        return (int) $this->decisionRequiredForQuery($userId, $roleCodes)
            ->select('COUNT(DISTINCT p.id)')
            ->distinct(false)
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function decisionRequiredForQuery(?int $userId, array $roleCodes): QueryBuilder
    {
        if ($userId === null) {
            return $this->decisionRequiredQuery();
        }

        $qb = $this->decisionRequiredQuery()
            ->andWhere($this->addressedExpr($roleCodes, 't', 'p'))
            ->setParameter('author', PurchaseTaskAssignment::AUTHOR)
            ->setParameter('user', $userId);

        if ($roleCodes !== []) {
            $qb->setParameter('roleCodes', $roleCodes, ArrayParameterType::STRING);
        }

        return $qb;
    }

    private function decisionRequiredQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.stages', 's')
            ->innerJoin('s.tasks', 't')
            ->andWhere('p.status IN (:inRoute)')
            ->andWhere('s.status = :active')
            ->andWhere('t.decision = :pending')
            ->setParameter('inRoute', [
                PurchaseStatus::ON_APPROVAL,
                PurchaseStatus::APPROVED,
                PurchaseStatus::INVOICE_PAID,
                PurchaseStatus::DELIVERED,
            ])
            ->setParameter('active', PurchaseStageStatus::ACTIVE)
            ->setParameter('pending', PurchaseTaskDecision::PENDING)
            ->distinct()
            ->addOrderBy('p.createdAt', 'ASC')
            ->addOrderBy('p.id', 'ASC');
    }

    /**
     * Список с фильтрами и пагинацией. Срочные — сверху, затем новые.
     *
     * @param int|null                  $createdById       только заявки этого автора (null = без ограничения)
     * @param list<PurchaseStatus>|null $statuses          ограничение по статусам (null = все)
     * @param int|null                  $approverUserId    только заявки, где пользователь есть в маршруте
     * @param list<string>              $approverRoleCodes его роли модуля — для ролевых задач маршрута
     * @param float|null                $minAmount         скрыть заявки дешевле порога (сумма считается из позиций)
     * @param bool                      $overdue           только заявки с открытым просроченным этапом
     * @return array{items: list<PurchaseRequest>, total: int}
     */
    public function findByFilters(
        ?int $createdById,
        ?array $statuses,
        ?string $search,
        int $page,
        int $pageSize,
        ?int $approverUserId = null,
        ?float $minAmount = null,
        array $approverRoleCodes = [],
        bool $overdue = false,
        ?string $progress = null,
    ): array {
        $ownerAndApprover = $createdById !== null && $approverUserId !== null;
        $qb = $this->createFilteredQueryBuilder(
            $ownerAndApprover ? null : $createdById,
            $statuses,
            $search,
            $minAmount,
            $overdue,
            $progress,
        );

        // «Я согласант» — заявки, где человек есть в маршруте: лично, через роль
        // или как автор задачи, адресованной заявителю. Вместе с createdBy —
        // свои ИЛИ назначенные: иначе зам видит заявку только в inbox.
        if ($approverUserId !== null) {
            $join = $ownerAndApprover ? 'leftJoin' : 'join';
            $qb->$join(PurchaseApprovalStage::class, 'fs', 'WITH', 'fs.purchaseRequest = pr')
                ->$join('fs.tasks', 'ft')
                ->setParameter('user', $approverUserId)
                ->setParameter('author', PurchaseTaskAssignment::AUTHOR)
                ->distinct();

            if ($approverRoleCodes !== []) {
                $qb->setParameter('roleCodes', $approverRoleCodes, ArrayParameterType::STRING);
            }

            $addressed = $this->addressedExpr($approverRoleCodes, 'ft', 'pr');
            if ($ownerAndApprover) {
                $qb->andWhere('pr.createdById = :createdById OR ' . $addressed)
                    ->setParameter('createdById', $createdById);
            } else {
                $qb->andWhere($addressed);
            }
        }

        $total = (int) (clone $qb)
            ->select($approverUserId !== null ? 'COUNT(DISTINCT pr.id)' : 'COUNT(pr.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $offset = ($page - 1) * $pageSize;
        if ($offset >= $total) {
            return ['items' => [], 'total' => $total];
        }

        $items = $qb
            ->leftJoin('pr.category', 'category')->addSelect('category')
            ->orderBy('pr.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        $this->warmUpListItems($items);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Задача адресована пользователю: лично, через роль модуля или как автору.
     *
     * @param list<string> $roleCodes
     */
    private function addressedExpr(array $roleCodes, string $task, string $request): string
    {
        $personal = sprintf(
            '%s.assigneeUserId = :user OR (%s.assignmentType = :author AND %s.createdById = :user)',
            $task,
            $task,
            $request,
        );

        return $roleCodes === []
            ? '(' . $personal . ')'
            : sprintf('(%s OR %s.roleCode IN (:roleCodes))', $personal, $task);
    }

    /**
     * Догрузить маршрут для страницы списка одним запросом.
     *
     * Презентеру списка этапы нужны у каждой строки: «у кого сейчас заявка» и
     * «моя подпись, которую ещё можно снять». Без этого Doctrine поднимает
     * коллекцию лениво на каждую строку — двадцать заявок, двадцать запросов.
     *
     * Fetch-join прямо в основной запрос делать нельзя: коллекция размножает
     * строки, и setMaxResults начинает резать не заявки, а их этапы. Поэтому
     * вторым запросом по id уже отобранной страницы — он подтягивает те же
     * объекты из identity map и заодно инициализирует их коллекции.
     *
     * @param list<PurchaseRequest> $items
     */
    private function warmUpListItems(array $items): void
    {
        if ($items === []) {
            return;
        }

        $ids = array_map(static fn (PurchaseRequest $request): int => $request->getId(), $items);

        $this->createQueryBuilder('wpr')
            ->leftJoin('wpr.stages', 'wst')->addSelect('wst')
            ->leftJoin('wst.tasks', 'wta')->addSelect('wta')
            ->andWhere('wpr.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $this->createQueryBuilder('pr')
            ->leftJoin('pr.items', 'item')->addSelect('item')
            ->andWhere('pr.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param int|null                  $createdById
     * @param list<PurchaseStatus>|null $statuses
     */
    private function createFilteredQueryBuilder(
        ?int $createdById,
        ?array $statuses,
        ?string $search,
        ?float $minAmount = null,
        bool $overdue = false,
        ?string $progress = null,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('pr');

        if ($minAmount !== null) {
            // Сумма не хранится в колонке (считается из позиций) — фильтруем скалярным подзапросом,
            // чтобы клон под COUNT(pr.id) работал без группировок.
            $qb->andWhere(
                '(SELECT COALESCE(SUM(i.quantity * i.estimatedPrice), 0)
                  FROM App\Entity\Purchase\PurchaseRequestItem i
                  WHERE i.purchaseRequest = pr) >= :minAmount'
            )->setParameter('minAmount', $minAmount);
        }

        if ($createdById !== null) {
            $qb->andWhere('pr.createdById = :createdById')
                ->setParameter('createdById', $createdById);
        }

        if ($overdue) {
            $qb->andWhere('EXISTS (
                SELECT 1 FROM App\Entity\Purchase\PurchaseApprovalStage overdueStage
                WHERE overdueStage.purchaseRequest = pr
                  AND overdueStage.status = :overdueStatus
                  AND overdueStage.dueAt IS NOT NULL
                  AND overdueStage.dueAt < :overdueNow
            )')
                ->setParameter('overdueStatus', PurchaseStageStatus::ACTIVE)
                ->setParameter('overdueNow', new \DateTimeImmutable());
        }

        if ($progress === 'new' || $progress === 'progress' || $progress === 'done') {
            $qb->andWhere('pr.progressStatus = :progressStatus')
                ->setParameter('progressStatus', PurchaseProgressStatus::from($progress));
        }

        if ($statuses !== null) {
            $qb->andWhere('pr.status IN (:statuses)')
                ->setParameter('statuses', $statuses);
        }

        if ($search !== null && $search !== '') {
            if (ctype_digit($search)) {
                $qb->andWhere('pr.id = :searchId OR LOWER(pr.title) LIKE :search')
                    ->setParameter('searchId', (int) $search);
            } else {
                $qb->andWhere('LOWER(pr.title) LIKE :search');
            }
            $qb->setParameter('search', '%' . mb_strtolower($search) . '%');
        }

        return $qb;
    }
}

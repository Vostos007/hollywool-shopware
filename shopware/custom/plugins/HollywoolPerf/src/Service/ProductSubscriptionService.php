<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Mail\Service\AbstractMailService;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;

class ProductSubscriptionService
{
    public const RESTOCK_MAIL_TEMPLATE_TYPE = 'hollywool_product_restocked';
    public const NOTIFICATION_CONSENT_VERSION = '2026-05-03';
    public const NOTIFICATION_CONSENT_TEXT = 'I agree to receive a one-time email when this product is back in stock.';
    public const MARKETING_CONSENT_VERSION = '2026-05-02';
    public const MARKETING_CONSENT_TEXT = 'I agree to receive Hollywool product news, offers, and project emails. I can unsubscribe at any time.';
    private const NOTIFICATION_CONSENT_TEXT_RU = 'Я согласен получить одноразовое письмо, когда этот товар снова появится в наличии.';
    private const MARKETING_CONSENT_TEXT_RU = 'Я согласен получать новости о товарах Hollywool, предложения и письма о проектах. Я могу отказаться от рассылки в любое время.';

    public function __construct(
        private readonly Connection $connection,
        private readonly AbstractMailService $mailService,
        private readonly NotifyMeCartLink $cartLink,
        private readonly EntityRepository $mailTemplateRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function subscribe(
        string $productId,
        string $email,
        string $salesChannelId,
        string $languageId,
        ?string $customerId,
        bool $notificationConsent,
        bool $marketingOptIn
    ): void {
        $email = mb_strtolower(trim($email));
        $isRussian = $this->isRussianLanguage($languageId);
        $product = $this->connection->fetchAssociative(
            <<<'SQL'
SELECT
    p.`product_number` AS productNumber,
    COALESCE(pt.`name`, p.`product_number`) AS productName,
    (
        SELECT scd.`url`
        FROM `sales_channel_domain` scd
        WHERE scd.`sales_channel_id` = :salesChannelId
          AND scd.`language_id` = :languageId
        ORDER BY scd.`created_at`
        LIMIT 1
    ) AS domainUrl,
    (
        SELECT su.`seo_path_info`
        FROM `seo_url` su
        WHERE su.`foreign_key` = p.`id`
          AND su.`route_name` = 'frontend.detail.page'
          AND su.`sales_channel_id` = :salesChannelId
          AND su.`language_id` = :languageId
          AND su.`is_canonical` = 1
          AND su.`is_deleted` = 0
        ORDER BY su.`updated_at` DESC
        LIMIT 1
    ) AS seoPath
FROM `product` p
LEFT JOIN `product_translation` pt
    ON pt.`product_id` = p.`id`
    AND pt.`product_version_id` = p.`version_id`
    AND pt.`language_id` = :languageId
WHERE p.`id` = :productId
  AND p.`version_id` = :liveVersionId
  AND p.`active` = 1
  AND p.`available_stock` <= 0
  AND NOT EXISTS (
      SELECT 1
      FROM `product` v
      WHERE v.`version_id` = p.`version_id`
        AND (v.`id` = p.`id` OR v.`parent_id` = p.`id`)
        AND v.`active` = 1
        AND v.`available` = 1
        AND v.`available_stock` >= COALESCE(v.`min_purchase`, p.`min_purchase`, 1)
  )
  AND EXISTS (
      SELECT 1
      FROM `product_visibility` pv
      WHERE pv.`product_version_id` = p.`version_id`
        AND pv.`sales_channel_id` = :salesChannelId
        AND pv.`visibility` >= 10
        AND (pv.`product_id` = p.`id` OR pv.`product_id` = p.`parent_id`)
  )
LIMIT 1
SQL,
            [
                'productId' => Uuid::fromHexToBytes($productId),
                'liveVersionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
            ],
            [
                'productId' => ParameterType::BINARY,
                'liveVersionId' => ParameterType::BINARY,
                'salesChannelId' => ParameterType::BINARY,
                'languageId' => ParameterType::BINARY,
            ]
        );
        if ($product === false) {
            throw new \InvalidArgumentException('product is not eligible for a stock subscription');
        }

        $domainUrl = rtrim((string) $product['domainUrl'], '/');
        if (!str_starts_with($domainUrl, 'https://')) {
            throw new \InvalidArgumentException('sales channel domain is not eligible for a stock subscription');
        }
        $seoPath = ltrim((string) $product['seoPath'], '/');
        $productUrl = $domainUrl . '/' . ($seoPath !== '' ? $seoPath : 'detail/' . $productId);

        $this->connection->executeStatement(
            <<<'SQL'
INSERT INTO `hollywool_product_subscription`
    (`id`, `product_id`, `product_number`, `product_name`, `product_url`, `email`, `customer_id`, `sales_channel_id`, `language_id`, `notification_consent_version`, `notification_consent_text`, `notification_consented_at`, `marketing_opt_in`, `marketing_source`, `marketing_consent_version`, `marketing_consent_text`, `marketing_consented_at`, `status`, `created_at`)
VALUES
    (:id, :productId, :productNumber, :productName, :productUrl, :email, :customerId, :salesChannelId, :languageId, :notificationConsentVersion, :notificationConsentText, :notificationConsentedAt, :marketingOptIn, :marketingSource, :marketingConsentVersion, :marketingConsentText, :marketingConsentedAt, 'active', NOW(3))
ON DUPLICATE KEY UPDATE
    `product_number` = VALUES(`product_number`),
    `product_name` = VALUES(`product_name`),
    `product_url` = VALUES(`product_url`),
    `customer_id` = VALUES(`customer_id`),
    `sales_channel_id` = VALUES(`sales_channel_id`),
    `language_id` = VALUES(`language_id`),
    `notification_consent_version` = VALUES(`notification_consent_version`),
    `notification_consent_text` = VALUES(`notification_consent_text`),
    `notification_consented_at` = VALUES(`notification_consented_at`),
    `marketing_opt_in` = VALUES(`marketing_opt_in`),
    `marketing_source` = VALUES(`marketing_source`),
    `marketing_consent_version` = VALUES(`marketing_consent_version`),
    `marketing_consent_text` = VALUES(`marketing_consent_text`),
    `marketing_consented_at` = VALUES(`marketing_consented_at`),
    `notified_at` = IF(`status` = 'sending', `notified_at`, NULL),
    `status` = IF(`status` = 'sending', 'sending', 'active'),
    `updated_at` = NOW(3)
SQL,
            [
                'id' => Uuid::randomBytes(),
                'productId' => Uuid::fromHexToBytes($productId),
                'productNumber' => (string) $product['productNumber'],
                'productName' => (string) $product['productName'],
                'productUrl' => $productUrl,
                'email' => $email,
                'customerId' => $customerId ? Uuid::fromHexToBytes($customerId) : null,
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'languageId' => Uuid::fromHexToBytes($languageId),
                'notificationConsentVersion' => $notificationConsent ? self::NOTIFICATION_CONSENT_VERSION : null,
                'notificationConsentText' => $notificationConsent ? ($isRussian ? self::NOTIFICATION_CONSENT_TEXT_RU : self::NOTIFICATION_CONSENT_TEXT) : null,
                'notificationConsentedAt' => $notificationConsent ? (new \DateTimeImmutable())->format('Y-m-d H:i:s.v') : null,
                'marketingOptIn' => $marketingOptIn ? 1 : 0,
                'marketingSource' => $marketingOptIn ? 'product_back_in_stock' : null,
                'marketingConsentVersion' => $marketingOptIn ? self::MARKETING_CONSENT_VERSION : null,
                'marketingConsentText' => $marketingOptIn ? ($isRussian ? self::MARKETING_CONSENT_TEXT_RU : self::MARKETING_CONSENT_TEXT) : null,
                'marketingConsentedAt' => $marketingOptIn ? (new \DateTimeImmutable())->format('Y-m-d H:i:s.v') : null,
            ]
        );
    }

    /**
     * Selects every subscription that is due a restock mail, and resolves which product the mail
     * is actually about. A subscription taken on a listing card is stored against the family
     * container, whose own `available_stock` is structurally zero, so the purchasable-again check
     * runs over the family's variants and the mail is addressed to the variant that came back.
     * For a subscription taken on a product page the subscribed product has no variants of its
     * own, the variant lookup collapses to that product, and the selection is unchanged.
     *
     * The family size (`variantCount`) counts every ACTIVE variant, sold-out ones included: the
     * storefront configurator does not hide a sold-out colour, it moves it into a visible
     * notify section (main.js, large colour configurator). A denominator of buyable-only
     * variants would send «All 1 options are back in stock» about a family whose other colours
     * the buyer still sees as sold out, contradicting the page the letter links to. A
     * deactivated variant leaves the denominator: the configurator never shows it at all.
     */
    public static function restockSelectionSql(): string
    {
        return <<<'SQL'
SELECT
    LOWER(HEX(s.`id`)) AS subscriptionId,
    LOWER(HEX(p.`id`)) AS productId,
    p.`product_number` AS productNumber,
    COALESCE(pt.`name`, s.`product_name`, p.`product_number`) AS productName,
    s.`email`,
    LOWER(HEX(s.`sales_channel_id`)) AS salesChannelId,
    LOWER(HEX(s.`language_id`)) AS languageId,
    locale.`code` AS localeCode,
    media.`path` AS mediaPath,
    IF(p.`id` = sp.`id`, 0, 1) AS isFamilySubscription,
    (
        SELECT COUNT(*)
        FROM `product` v
        WHERE v.`version_id` = sp.`version_id`
          AND v.`parent_id` = sp.`id`
          AND v.`active` = 1
    ) AS variantCount,
    (
        SELECT COUNT(*)
        FROM `product` v
        WHERE v.`version_id` = sp.`version_id`
          AND v.`parent_id` = sp.`id`
          AND v.`active` = 1
          AND v.`available` = 1
          AND v.`available_stock` >= COALESCE(v.`min_purchase`, sp.`min_purchase`, 1)
    ) AS restockedVariantCount,
    (
        SELECT GROUP_CONCAT(
            DISTINCT CONCAT(pgt.`name`, ': ', pgot.`name`)
            ORDER BY pgt.`name` SEPARATOR ' · '
        )
        FROM `property_group_option` pgo
        INNER JOIN `property_group_option_translation` pgot
            ON pgot.`property_group_option_id` = pgo.`id`
            AND pgot.`language_id` = s.`language_id`
        INNER JOIN `property_group_translation` pgt
            ON pgt.`property_group_id` = pgo.`property_group_id`
            AND pgt.`language_id` = s.`language_id`
        WHERE JSON_CONTAINS(
            COALESCE(p.`option_ids`, JSON_ARRAY()),
            JSON_QUOTE(LOWER(HEX(pgo.`id`)))
        ) = 1
    ) AS characteristics,
    (
        SELECT scd.`url`
        FROM `sales_channel_domain` scd
        WHERE scd.`sales_channel_id` = s.`sales_channel_id`
          AND scd.`language_id` = s.`language_id`
        ORDER BY scd.`created_at`
        LIMIT 1
    ) AS domainUrl,
    (
        SELECT su.`seo_path_info`
        FROM `seo_url` su
        WHERE su.`foreign_key` = p.`id`
          AND su.`route_name` = 'frontend.detail.page'
          AND su.`sales_channel_id` = s.`sales_channel_id`
          AND su.`language_id` = s.`language_id`
          AND su.`is_canonical` = 1
          AND su.`is_deleted` = 0
        ORDER BY su.`updated_at` DESC
        LIMIT 1
    ) AS seoPath
FROM `hollywool_product_subscription` s
INNER JOIN `product` sp
    ON sp.`id` = s.`product_id`
    AND sp.`version_id` = :liveVersionId
INNER JOIN `product` p
    ON p.`version_id` = :liveVersionId
    AND p.`id` = COALESCE(
        (
            SELECT v.`id`
            FROM `product` v
            WHERE v.`parent_id` = sp.`id`
              AND v.`version_id` = sp.`version_id`
              AND v.`active` = 1
              AND v.`available` = 1
              AND v.`available_stock` >= COALESCE(v.`min_purchase`, sp.`min_purchase`, 1)
            ORDER BY v.`available_stock` DESC, v.`product_number` ASC
            LIMIT 1
        ),
        (
            SELECT v.`id`
            FROM `product` v
            WHERE v.`id` = sp.`id`
              AND v.`version_id` = sp.`version_id`
              AND v.`active` = 1
              AND v.`available` = 1
              AND v.`available_stock` >= COALESCE(v.`min_purchase`, sp.`min_purchase`, 1)
        )
    )
INNER JOIN `language` language ON language.`id` = s.`language_id`
INNER JOIN `locale` locale ON locale.`id` = language.`locale_id`
INNER JOIN `sales_channel` sc
    ON sc.`id` = s.`sales_channel_id`
    AND sc.`active` = 1
LEFT JOIN `product_translation` pt
    ON pt.`product_id` = p.`id`
    AND pt.`product_version_id` = p.`version_id`
    AND pt.`language_id` = s.`language_id`
LEFT JOIN `product_media` pm
    ON pm.`id` = p.`product_media_id`
    AND pm.`version_id` = p.`product_media_version_id`
LEFT JOIN `media` media ON media.`id` = pm.`media_id`
WHERE s.`status` = 'active'
  AND s.`notification_consent_version` IS NOT NULL
  AND s.`notification_consented_at` IS NOT NULL
  AND sp.`active` = 1
  AND EXISTS (
      SELECT 1
      FROM `product_visibility` pv
      WHERE pv.`product_version_id` = p.`version_id`
        AND pv.`sales_channel_id` = s.`sales_channel_id`
        AND pv.`visibility` >= 10
        AND (pv.`product_id` = p.`id` OR pv.`product_id` = p.`parent_id`)
  )
SQL;
    }

    /**
     * Filter of a targeted notification run. The stock importer reports the restocked
     * CHILD's id, while listing-card subscriptions sit on the family container — matching
     * only `s.product_id` would return zero rows and delay the mail until the scheduled
     * scan. A subscription is due when the reported product is the subscribed product
     * itself or a child of it (review PR #232).
     */
    public static function restockTargetedFilterSql(): string
    {
        return <<<'SQL'
  AND (
      s.`product_id` IN (:productIds)
      OR s.`product_id` IN (
          SELECT c.`parent_id`
          FROM `product` c
          WHERE c.`version_id` = :liveVersionId
            AND c.`id` IN (:productIds)
      )
  )
SQL;
    }

    /**
     * @param list<string> $productIds
     *
     * @return array{eligible:int,sent:int,failed:int,dryRun:bool}
     */
    public function notifyRestocked(array $productIds, Context $context, bool $dryRun = false): array
    {
        $productIds = array_values(array_filter(array_unique($productIds), static fn (string $id): bool => Uuid::isValid($id)));

        $sql = self::restockSelectionSql();

        $params = ['liveVersionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];
        $types = ['liveVersionId' => ParameterType::BINARY];

        if ($productIds !== []) {
            $sql .= "\n" . self::restockTargetedFilterSql();
            $params['productIds'] = array_map(static fn (string $id): string => Uuid::fromHexToBytes($id), $productIds);
            $types['productIds'] = ArrayParameterType::BINARY;
        }

        $rows = $this->connection->fetchAllAssociative($sql, $params, $types);

        if ($rows === []) {
            // Nothing to send and a selection that stopped matching look identical from here.
            // The count of subscriptions still waiting tells the two apart in the log.
            $this->logger->info('hollywool.product_subscription.nothing_to_send', [
                'waiting' => (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM `hollywool_product_subscription` WHERE `status` = 'active' AND `notification_consented_at` IS NOT NULL"
                ),
            ]);
        }

        if ($dryRun) {
            return ['eligible' => \count($rows), 'sent' => 0, 'failed' => 0, 'dryRun' => true];
        }

        // Provisioning gate (review P1, PR #272): this config can be deployed before
        // scripts/install_restock_notify_mail.py has run, and a deploy of the plugin
        // files alone neither installs nor verifies the template. A missing template
        // must not burn subscriptions: the scan aborts loudly here, every row keeps
        // its 'active' status, and the next scan after the installer picks them up.
        // Only a claimed-and-then-failed send may set 'error'.
        try {
            $templates[Defaults::LANGUAGE_SYSTEM] = $this->restockMailTemplate(Defaults::LANGUAGE_SYSTEM);
        } catch (\RuntimeException $e) {
            $this->logger->error('hollywool.product_subscription.restock_mail_template_missing', [
                'exception' => $e,
                'waiting' => \count($rows),
            ]);

            return ['eligible' => \count($rows), 'sent' => 0, 'failed' => 0, 'dryRun' => false];
        }

        $sent = 0;
        $failed = 0;
        $templates = [];

        foreach ($rows as $row) {
            $productName = (string) ($row['productName'] ?: $row['productNumber']);
            $domainUrl = rtrim((string) $row['domainUrl'], '/');
            $seoPath = ltrim((string) $row['seoPath'], '/');
            $email = (string) $row['email'];
            if ($seoPath === '') {
                $seoPath = 'detail/' . (string) $row['productId'];
            }
            if (!str_starts_with($domainUrl, 'https://') || $seoPath === '') {
                $this->connection->executeStatement(
                    "UPDATE `hollywool_product_subscription` SET `status` = 'error', `updated_at` = NOW(3) WHERE `id` = :id AND `status` = 'active'",
                    ['id' => Uuid::fromHexToBytes((string) $row['subscriptionId'])]
                );
                ++$failed;
                continue;
            }
            $productUrl = $domainUrl . '/' . $seoPath;
            $mediaPath = ltrim((string) $row['mediaPath'], '/');
            $imageUrl = $mediaPath !== '' ? $domainUrl . '/' . $mediaPath : null;
            $characteristics = trim((string) $row['characteristics']);
            $scope = self::restockScopeLine(
                (int) $row['isFamilySubscription'] === 1,
                (int) $row['restockedVariantCount'],
                (int) $row['variantCount'],
                (string) $row['localeCode']
            );
            $cartUrl = $this->cartLink->build(
                $domainUrl,
                (string) $row['salesChannelId'],
                (string) $row['productId'],
                1,
                time() + 604800
            );
            $claimed = $this->connection->executeStatement(
                "UPDATE `hollywool_product_subscription` SET `status` = 'sending', `updated_at` = NOW(3) WHERE `id` = :id AND `status` = 'active'",
                ['id' => Uuid::fromHexToBytes((string) $row['subscriptionId'])]
            );
            if ($claimed !== 1) {
                continue;
            }

            try {
                // The letter lives in a native mail template (four locales, subject
                // included), installed by scripts/install_restock_notify_mail.py. The
                // subscription's own language decides the translation; the system
                // language answers for anything the installer did not cover.
                $languageId = (string) $row['languageId'];
                if (!isset($templates[$languageId])) {
                    $templates[$languageId] = $this->restockMailTemplate($languageId);
                }
                $template = $templates[$languageId];
                $translation = $template->getTranslations()
                    ->filterByLanguageId($languageId)
                    ->first()
                    ?? $template->getTranslations()
                        ->filterByLanguageId(Defaults::LANGUAGE_SYSTEM)
                        ->first();

                $mail = $this->mailService->send(
                    [
                        'recipients' => [$email => $email],
                        'salesChannelId' => (string) $row['salesChannelId'],
                        'senderName' => $translation->getSenderName() ?: 'Hollywool',
                        'subject' => (string) $translation->getSubject(),
                        'contentHtml' => (string) $translation->getContentHtml(),
                        'contentPlain' => (string) $translation->getContentPlain(),
                        'templateId' => $template->getId(),
                        // The letter footer invites a reply; the transactional sender
                        // (noreply@) has no inbox, so the reply must land somewhere read.
                        'replyTo' => 'info@hollywool.eu',
                    ],
                    $context,
                    [
                        'eventName' => 'hollywool.product_subscription.restocked',
                        'productName' => $productName,
                        'productNumber' => (string) $row['productNumber'],
                        'productUrl' => $productUrl,
                        'cartUrl' => $cartUrl,
                        'imageUrl' => $imageUrl,
                        'characteristics' => $characteristics,
                        'restockScope' => $scope,
                    ]
                );
            } catch (\Throwable $e) {
                $this->logger->error('hollywool.product_subscription.restock_mail_failed', [
                    'subscriptionId' => (string) $row['subscriptionId'],
                    'productNumber' => (string) $row['productNumber'],
                    'exception' => $e,
                ]);
                $this->connection->executeStatement(
                    "UPDATE `hollywool_product_subscription` SET `status` = 'error', `updated_at` = NOW(3) WHERE `id` = :id AND `status` = 'sending'",
                    ['id' => Uuid::fromHexToBytes((string) $row['subscriptionId'])]
                );
                ++$failed;
                continue;
            }

            if ($mail === null) {
                $this->logger->error('hollywool.product_subscription.restock_mail_not_sent', [
                    'subscriptionId' => (string) $row['subscriptionId'],
                    'productNumber' => (string) $row['productNumber'],
                ]);
                $this->connection->executeStatement(
                    "UPDATE `hollywool_product_subscription` SET `status` = 'error', `updated_at` = NOW(3) WHERE `id` = :id AND `status` = 'sending'",
                    ['id' => Uuid::fromHexToBytes((string) $row['subscriptionId'])]
                );
                ++$failed;
                continue;
            }

            $updated = $this->connection->executeStatement(
                "UPDATE `hollywool_product_subscription` SET `status` = 'notified', `notified_at` = NOW(3), `updated_at` = NOW(3) WHERE `id` = :id AND `status` = 'sending'",
                ['id' => Uuid::fromHexToBytes((string) $row['subscriptionId'])]
            );
            if ($updated !== 1) {
                throw new \RuntimeException('restock mail sent but subscription receipt was not stored');
            }
            ++$sent;
        }

        return ['eligible' => \count($rows), 'sent' => $sent, 'failed' => $failed, 'dryRun' => false];
    }

    private function isRussianLanguage(string $languageId): bool
    {
        $locale = $this->connection->fetchOne(
            <<<'SQL'
SELECT locale.`code`
FROM `language` language
INNER JOIN `locale` locale ON locale.`id` = language.`locale_id`
WHERE language.`id` = :languageId
SQL,
            ['languageId' => Uuid::fromHexToBytes($languageId)],
            ['languageId' => ParameterType::BINARY]
        );

        return \is_string($locale) && str_starts_with(strtolower($locale), 'ru');
    }

    /**
     * A family subscription is answered by whichever variant came back, so the mail has to say how
     * much of the family that is. One colour out of twenty must not read as "the yarn is in stock".
     */
    /**
     * Строка пишется на языке ПОКУПАТЕЛЯ, а не на английском «для всех остальных».
     * Ревью PR #232: ветка различала только русский, поэтому немец и француз получали бы
     * английскую фразу внутри своего письма. Живые локали спрашиваются у магазина
     * (`scripts/live_locales.py`); здесь перечислены те, для которых текст написан, а
     * английский остаётся ответом на незнакомый язык, а не «языком по умолчанию».
     */
    private const RESTOCK_SCOPE_TEXT = [
        'ru' => [
            'all' => 'Снова в наличии все %d вариантов.',
            'some' => 'Вернулся не весь ассортимент: снова в наличии %d из %d вариантов, остальные пока распроданы.',
        ],
        'de' => [
            'all' => 'Alle %d Varianten sind wieder verfügbar.',
            'some' => 'Nicht das ganze Sortiment ist zurück: %d von %d Varianten sind wieder da, die übrigen sind weiterhin ausverkauft.',
        ],
        'fr' => [
            'all' => 'Les %d coloris sont de nouveau disponibles.',
            'some' => 'La gamme n’est pas revenue en entier : %d coloris sur %d sont de nouveau disponibles, les autres restent épuisés.',
        ],
        'en' => [
            'all' => 'All %d options are back in stock.',
            'some' => 'Only part of the range is back: %d of %d options, the rest are still sold out.',
        ],
    ];

    public static function restockScopeLine(bool $isFamily, int $restockedVariants, int $variantCount, string|false $localeCode = 'en-GB'): string
    {
        if (!$isFamily || $variantCount < 1) {
            return '';
        }

        $language = strtolower(substr((string) $localeCode, 0, 2));
        $text = self::RESTOCK_SCOPE_TEXT[$language] ?? self::RESTOCK_SCOPE_TEXT['en'];

        return $restockedVariants >= $variantCount
            ? sprintf($text['all'], $variantCount)
            : sprintf($text['some'], $restockedVariants, $variantCount);
    }

    /**
     * The restock letter is a native mail template, installed per locale by
     * scripts/install_restock_notify_mail.py. A missing template is a provisioning
     * error, not a per-subscription failure: the run gates on it before claiming
     * anything, so subscriptions stay 'active' and are mailed by the first scan
     * after the installer has run.
     */
    private function restockMailTemplate(string $languageId): MailTemplateEntity
    {
        $criteria = new Criteria();
        $criteria->addAssociation('translations');
        $criteria->addFilter(new EqualsFilter('mailTemplateType.technicalName', self::RESTOCK_MAIL_TEMPLATE_TYPE));
        $criteria->setLimit(1);

        $template = $this->mailTemplateRepository->search(
            $criteria,
            new Context(
                new SystemSource(),
                [],
                Defaults::CURRENCY,
                array_values(array_unique([$languageId, Defaults::LANGUAGE_SYSTEM])),
            ),
        )->first();

        if ($template === null) {
            throw new \RuntimeException(
                'restock mail template missing: run scripts/install_restock_notify_mail.py --apply'
            );
        }

        return $template;
    }
}

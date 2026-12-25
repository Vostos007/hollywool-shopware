<?php declare(strict_types=1);

/**
 * Class constants referenced by storefront templates via Twig's constant().
 * Values mirror Shopware 6.7.12.1.
 */

namespace Shopware\Core\Checkout\Cart\LineItem {
    class LineItem
    {
        public const CONTAINER_LINE_ITEM = 'container';
        public const DISCOUNT_LINE_ITEM = 'discount';
        public const PRODUCT_LINE_ITEM_TYPE = 'product';
    }
}

namespace Shopware\Core\Checkout\Cart\Price\Struct {
    class CartPrice
    {
        public const TAX_STATE_FREE = 'tax-free';
        public const TAX_STATE_GROSS = 'gross';
    }
}

namespace Shopware\Core\Checkout\Customer {
    class CustomerEntity
    {
        public const ACCOUNT_TYPE_PRIVATE = 'private';
        public const ACCOUNT_TYPE_BUSINESS = 'business';
    }
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderTransaction {
    class OrderTransactionStates
    {
        public const STATE_OPEN = 'open';
        public const STATE_UNCONFIRMED = 'unconfirmed';
        public const STATE_CANCELLED = 'cancelled';
        public const STATE_FAILED = 'failed';
        public const STATE_REMINDED = 'reminded';
    }
}

namespace Shopware\Core\Checkout\Order {
    class OrderStates
    {
        public const STATE_OPEN = 'open';
        public const STATE_CANCELLED = 'cancelled';
    }
}

namespace Shopware\Core\Checkout\Order\SalesChannel {
    class OrderService
    {
        public const ALLOWED_TRANSACTION_STATES = ['open', 'unconfirmed', 'reminded'];
        public const CUSTOMER_COMMENT_KEY = 'customerComment';
    }
}

namespace Shopware\Core\Content\Newsletter\SalesChannel {
    class NewsletterSubscribeRoute
    {
        public const OPTION_SUBSCRIBE = 'subscribe';
        public const OPTION_DIRECT = 'direct';
        public const STATUS_NOT_SET = 'notSet';
        public const STATUS_OPT_IN = 'optIn';
        public const STATUS_DIRECT = 'direct';
    }
}

namespace Shopware\Core\Content\Product\Aggregate\ProductFeatureSet {
    class ProductFeatureSetDefinition
    {
        public const TYPE_PRODUCT_ATTRIBUTE = 'attribute';
        public const TYPE_PRODUCT_CUSTOM_FIELD = 'customField';
        public const TYPE_PRODUCT_PROPERTY = 'property';
        public const TYPE_PRODUCT_REFERENCE_PRICE = 'referencePrice';
    }
}

namespace Shopware\Core\Content\Product {
    require_once __DIR__ . '/../wave4_render/product_definition_stub.php';

    class State
    {
        public const IS_PHYSICAL = 'is-physical';
        public const IS_DOWNLOAD = 'is-download';
    }
}

namespace Shopware\Core\System\CustomField {
    class CustomFieldTypes
    {
        public const BOOL = 'bool';
        public const DATETIME = 'datetime';
        public const FLOAT = 'float';
        public const HTML = 'html';
        public const INT = 'int';
        public const TEXT = 'text';
    }
}

namespace Shopware\Storefront\Controller {
    class FormController
    {
        public const SUBSCRIBE = 'subscribe';
        public const UNSUBSCRIBE = 'unsubscribe';
    }
}

namespace Shopware\Storefront\Framework\Captcha {
    class BasicCaptcha
    {
        public const CAPTCHA_REQUEST_PARAMETER = 'shopware_basic_captcha_confirm';
    }

    class GoogleReCaptchaV2
    {
        public const CAPTCHA_REQUEST_PARAMETER = 'shopware_recaptcha_v2';
    }

    class GoogleReCaptchaV3
    {
        public const CAPTCHA_REQUEST_PARAMETER = 'shopware_recaptcha_v3';
    }

    class HoneypotCaptcha
    {
        public const CAPTCHA_REQUEST_PARAMETER = 'shopware_honeypot';
    }
}

namespace Hollywool\Perf\Storefront\Captcha {
    class JsProofCaptcha
    {
        public const NONCE_PARAMETER = 'hw_js_proof_nonce';
        public const PROOF_PARAMETER = 'hw_js_proof';
    }
}

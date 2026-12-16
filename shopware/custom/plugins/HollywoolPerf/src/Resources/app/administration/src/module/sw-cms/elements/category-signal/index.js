import './component';
import './config';
import './preview';

Shopware.Service('cmsService').registerCmsElement({
    name: 'hollywool-category-signal',
    label: 'Hollywool category signal',
    component: 'sw-cms-el-hollywool-category-signal',
    configComponent: 'sw-cms-el-config-hollywool-category-signal',
    previewComponent: 'sw-cms-el-preview-hollywool-category-signal',
    defaultConfig: {
        mode: {
            source: 'static',
            value: 'seo_fallback',
        },
        manualVariant: {
            source: 'static',
            value: 'default',
        },
        autoSignals: {
            source: 'static',
            value: ['discounted_products'],
        },
        eyebrow: {
            source: 'static',
            value: '',
        },
        headline: {
            source: 'static',
            value: '',
        },
        body: {
            source: 'static',
            value: '',
        },
        code: {
            source: 'static',
            value: '',
        },
        ctaLabel: {
            source: 'static',
            value: '',
        },
        ctaUrl: {
            source: 'static',
            value: '',
        },
        mediaId: {
            source: 'static',
            value: '',
        },
        productNumber: {
            source: 'static',
            value: '',
        },
        validFrom: {
            source: 'static',
            value: '',
        },
        validUntil: {
            source: 'static',
            value: '',
        },
    },
});

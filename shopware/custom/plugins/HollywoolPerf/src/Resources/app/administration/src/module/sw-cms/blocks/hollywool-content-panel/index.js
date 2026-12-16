import './component';
import './preview';

Shopware.Service('cmsService').registerCmsBlock({
    name: 'hollywool-content-panel',
    label: 'Hollywool content panel',
    category: 'text-image',
    component: 'sw-cms-block-hollywool-content-panel',
    previewComponent: 'sw-cms-preview-block-hollywool-content-panel',
    defaultConfig: {},
    slots: {
        panel: 'hollywool-content-panel',
    },
});
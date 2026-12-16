Shopware.Component.register('sw-cms-el-preview-hollywool-content-panel', {
    props: {
        element: {
            type: Object,
            required: false,
            default: null,
        },
        elementData: {
            type: Object,
            required: false,
            default: null,
        },
    },

    computed: {
        elementConfig() {
            return this.element?.config ?? this.elementData?.config ?? {};
        },

        previewEyebrow() {
            return this.elementConfig.eyebrow?.value || 'Eyebrow';
        },

        previewHeading() {
            return this.elementConfig.heading?.value || 'Editable content panel';
        },

        previewBody() {
            return this.elementConfig.body?.value || 'Copy, media and products are managed in Shopware CMS.';
        },
    },

    template: `
        <div class="sw-cms-el-preview-hollywool-content-panel">
            <div class="sw-cms-el-preview-hollywool-content-panel__media"></div>
            <div>
                <small>{{ previewEyebrow }}</small>
                <h3>{{ previewHeading }}</h3>
                <p>{{ previewBody }}</p>
            </div>
        </div>
    `,
});
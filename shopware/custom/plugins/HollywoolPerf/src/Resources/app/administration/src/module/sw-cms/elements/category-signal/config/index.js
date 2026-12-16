const { Mixin } = Shopware;

Shopware.Component.register('sw-cms-el-config-hollywool-category-signal', {
    mixins: [
        Mixin.getByName('cms-element'),
    ],

    created() {
        this.initElementConfig('hollywool-category-signal');
    },

    computed: {
        modeOptions() {
            return [
                { value: 'seo_fallback', label: 'SEO fallback' },
                { value: 'auto', label: 'Auto' },
                { value: 'manual', label: 'Manual override' },
            ];
        },

        variantOptions() {
            return [
                { value: 'default', label: 'Default' },
                { value: 'promo', label: 'Promo' },
                { value: 'featured', label: 'Featured product' },
                { value: 'tip', label: 'Tip' },
                { value: 'event', label: 'Event' },
            ];
        },
    },

    template: `
        <div class="sw-cms-el-config-hollywool-category-signal">
            <sw-single-select
                label="Mode"
                :options="modeOptions"
                v-model:value="element.config.mode.value">
            </sw-single-select>

            <sw-single-select
                label="Manual variant"
                :options="variantOptions"
                v-model:value="element.config.manualVariant.value">
            </sw-single-select>

            <sw-switch-field
                label="Auto: discounted products"
                v-model:value="element.config.autoSignals.value"
                true-value="discounted_products"
                false-value="">
            </sw-switch-field>

            <sw-text-field
                label="Eyebrow"
                v-model:value="element.config.eyebrow.value">
            </sw-text-field>

            <sw-text-field
                label="Headline"
                v-model:value="element.config.headline.value">
            </sw-text-field>

            <sw-textarea-field
                label="Body"
                v-model:value="element.config.body.value">
            </sw-textarea-field>

            <sw-text-field
                label="Code"
                v-model:value="element.config.code.value">
            </sw-text-field>

            <sw-text-field
                label="CTA label"
                v-model:value="element.config.ctaLabel.value">
            </sw-text-field>

            <sw-text-field
                label="CTA URL"
                v-model:value="element.config.ctaUrl.value">
            </sw-text-field>

            <sw-text-field
                label="Media ID"
                v-model:value="element.config.mediaId.value">
            </sw-text-field>

            <sw-text-field
                label="Product number"
                v-model:value="element.config.productNumber.value">
            </sw-text-field>

            <sw-text-field
                label="Valid from"
                placeholder="2026-05-15 09:00:00"
                v-model:value="element.config.validFrom.value">
            </sw-text-field>

            <sw-text-field
                label="Valid until"
                placeholder="2026-05-18 23:59:59"
                v-model:value="element.config.validUntil.value">
            </sw-text-field>
        </div>
    `,
});

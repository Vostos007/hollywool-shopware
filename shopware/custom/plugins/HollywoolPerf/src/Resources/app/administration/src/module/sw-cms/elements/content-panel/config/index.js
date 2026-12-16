const { Mixin } = Shopware;

Shopware.Component.register('sw-cms-el-config-hollywool-content-panel', {
    mixins: [Mixin.getByName('cms-element')],

    created() {
        this.initElementConfig('hollywool-content-panel');
    },

    computed: {
        sortingOptions() {
            return [
                { value: 'name', label: 'Product name' },
                { value: 'releaseDate', label: 'Release date' },
            ];
        },

        seasonOptions() {
            return [
                { value: '', label: 'Any season' },
                { value: 'winter', label: 'Winter' },
                { value: 'spring', label: 'Spring' },
                { value: 'summer', label: 'Summer' },
                { value: 'autumn', label: 'Autumn' },
                { value: 'autumn-winter', label: 'Autumn / winter' },
            ];
        },
    },

    template: `
        <div class="sw-cms-el-config-hollywool-content-panel">
            <sw-switch-field
                label="Visible"
                v-model:value="element.config.visible.value">
            </sw-switch-field>

            <sw-single-select
                label="Season (Paris calendar)"
                :options="seasonOptions"
                v-model:value="element.config.scheduleSeason.value">
            </sw-single-select>

            <sw-text-field
                label="Locales"
                help-text="Comma-separated locale or language id, e.g. en-GB, de-DE"
                v-model:value="element.config.scheduleLocales.value">
            </sw-text-field>

            <sw-text-field
                label="Sales channel ids"
                help-text="Comma-separated sales channel UUIDs; empty = any channel on this layout"
                v-model:value="element.config.scheduleSalesChannelIds.value">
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

            <sw-text-field
                label="Eyebrow"
                v-model:value="element.config.eyebrow.value">
            </sw-text-field>

            <sw-text-field
                label="Heading"
                v-model:value="element.config.heading.value">
            </sw-text-field>

            <sw-textarea-field
                label="Body"
                :model-value="element.config.body.value"
                @update:model-value="element.config.body.value = $event">
            </sw-textarea-field>

            <sw-text-field
                label="CTA label"
                v-model:value="element.config.ctaLabel.value">
            </sw-text-field>

            <sw-text-field
                label="CTA URL"
                placeholder="/en/yarn/"
                help-text="Only https/http, mailto, tel or root paths like /en/yarn/. Relative paths with ../ are rejected."
                v-model:value="element.config.ctaUrl.value">
            </sw-text-field>

            <sw-media-field
                label="Desktop media"
                v-model:value="element.config.desktopMedia.value">
            </sw-media-field>

            <sw-media-field
                label="Mobile media"
                v-model:value="element.config.mobileMedia.value">
            </sw-media-field>

            <sw-entity-single-select
                entity="product_stream"
                label="Product stream"
                v-model:value="element.config.productStream.value">
            </sw-entity-single-select>

            <sw-number-field
                label="Product limit"
                :min="1"
                :max="24"
                v-model:value="element.config.productStreamLimit.value">
            </sw-number-field>

            <sw-single-select
                label="Product sorting"
                :options="sortingOptions"
                v-model:value="element.config.productStreamSorting.value">
            </sw-single-select>

            <sw-switch-field
                label="Fallback block enabled"
                v-model:value="element.config.fallbackEnabled.value">
            </sw-switch-field>

            <template v-if="element.config.fallbackEnabled.value">
                <sw-text-field
                    label="Fallback heading"
                    v-model:value="element.config.fallbackHeading.value">
                </sw-text-field>

                <sw-textarea-field
                    label="Fallback body"
                    :model-value="element.config.fallbackBody.value"
                    @update:model-value="element.config.fallbackBody.value = $event">
                </sw-textarea-field>

                <sw-text-field
                    label="Fallback CTA label"
                    v-model:value="element.config.fallbackCtaLabel.value">
                </sw-text-field>

                <sw-text-field
                    label="Fallback CTA URL"
                    help-text="Only https/http, mailto, tel or root paths like /en/yarn/. Relative paths with ../ are rejected."
                    v-model:value="element.config.fallbackCtaUrl.value">
                </sw-text-field>

                <sw-media-field
                    label="Fallback desktop media"
                    v-model:value="element.config.fallbackDesktopMedia.value">
                </sw-media-field>

                <sw-media-field
                    label="Fallback mobile media"
                    v-model:value="element.config.fallbackMobileMedia.value">
                </sw-media-field>

                <sw-entity-single-select
                    entity="product_stream"
                    label="Fallback product stream"
                    v-model:value="element.config.fallbackProductStream.value">
                </sw-entity-single-select>
            </template>
        </div>
    `,
});
const { Mixin } = Shopware;

Shopware.Component.register('sw-cms-el-hollywool-content-panel', {
    mixins: [Mixin.getByName('cms-element')],

    template: `
        <section class="sw-cms-el-hollywool-content-panel">
            <small v-if="element.config.eyebrow.value">{{ element.config.eyebrow.value }}</small>
            <h2>{{ element.config.heading.value || 'Content panel' }}</h2>
            <p v-if="element.config.body.value">{{ element.config.body.value }}</p>
            <span v-if="element.config.ctaLabel.value">{{ element.config.ctaLabel.value }}</span>
        </section>
    `,
});

const { Mixin } = Shopware;

Shopware.Component.register('sw-cms-el-hollywool-category-signal', {
    mixins: [
        Mixin.getByName('cms-element'),
    ],

    created() {
        this.initElementConfig('hollywool-category-signal');
    },

    computed: {
        headline() {
            return this.element.config.headline.value || 'Category signal';
        },

        body() {
            return this.element.config.body.value || 'Manual, automatic discount, or SEO fallback content will render here.';
        },
    },

    template: `
        <div class="sw-cms-el-hollywool-category-signal">
            <strong>{{ headline }}</strong>
            <p>{{ body }}</p>
        </div>
    `,
});

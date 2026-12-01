export function validTemplate(template) {
    return template && typeof template.id === 'string' && typeof template.title === 'string'
        && template.title.trim().length > 0 && template.title.length <= 120
        && typeof template.body === 'string' && template.body.trim().length > 0
        && template.body.length <= 1600 && typeof template.active === 'boolean';
}

export function readTemplates(key) {
    try {
        const saved = JSON.parse(window.localStorage.getItem(key) || '{}');
        return Object.fromEntries(Object.entries(saved).filter(([id, template]) => validTemplate(template) && id === template.id)
            .map(([id, template]) => {
                const oldTitle = template.title.trim();
                const tier = /^Annual December Senior Assistance$/i.test(oldTitle)
                    ? '60–89'
                    : /^LGU Age (90|100) Cash Gift$/i.exec(oldTitle)?.[1];
                if (!tier) return [id, template];

                const title = `December Assistance Program (${tier})`;
                return [id, { ...template, title, body: template.body.replaceAll(oldTitle, title) }];
            }));
    } catch {
        return {};
    }
}

export default function templateState(key) {
    return {
        seedTemplates: [],
        retiredTemplateIds: [],
        overrides: {},
        init() {
            this.seedTemplates = JSON.parse(this.$el.dataset.templates || '[]');
            this.retiredTemplateIds = JSON.parse(this.$el.dataset.retiredTemplates || '[]');
            this.overrides = readTemplates(key);
        },
        refreshTemplates(event) {
            if (event.key !== key && event.detail?.key !== key) return;
            this.overrides = event.detail?.templates ?? readTemplates(key);
        },
        availableTemplates() {
            const templates = new Map(this.seedTemplates.map(template => [template.id, template]));
            Object.values(this.overrides).filter(template => !this.retiredTemplateIds.includes(template.id))
                .forEach(template => templates.set(template.id, template));
            return [...templates.values()].filter(template => template.active);
        },
        persistTemplate(template) {
            if (!validTemplate(template)) return;
            this.overrides = { ...readTemplates(key), ...this.overrides, [template.id]: template };
            try { window.localStorage.setItem(key, JSON.stringify(this.overrides)); } catch {}
            this.publishTemplates();
        },
        removeTemplateOverride(id) {
            const remaining = { ...readTemplates(key), ...this.overrides };
            delete remaining[id];
            try {
                window.localStorage.setItem(key, JSON.stringify(remaining));
            } catch {
                return false;
            }
            this.overrides = remaining;
            this.publishTemplates();
            return true;
        },
        publishTemplates() {
            if (typeof window !== 'undefined') {
                window.dispatchEvent(new CustomEvent('sms-templates-updated', { detail: { key, templates: this.overrides } }));
            }
        },
    };
}

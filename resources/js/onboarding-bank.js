export default function promptBankEditor(rows, defaults, limit) {
    return {
        prompts: rows.map((row, index) => ({ ...row, _key: `prompt-${index}` })),
        nextKey: rows.length,
        selected: [],
        query: '',
        dirty: false,
        submitting: false,
        init() {
            this.$watch('prompts', () => { this.dirty = true; });
        },
        get visiblePrompts() {
            const query = this.query.trim().toLocaleLowerCase();
            return this.prompts.filter(row => [row.text, row.topic, row.intent, row.language]
                .some(value => String(value ?? '').toLocaleLowerCase().includes(query)));
        },
        get payload() {
            return JSON.stringify(this.prompts.map(({ _key, ...row }) => row));
        },
        add() {
            if (this.prompts.length >= limit) return;
            this.prompts.unshift({ text: '', ...defaults, _key: `prompt-${this.nextKey++}` });
            this.query = '';
        },
        remove(key) {
            this.prompts = this.prompts.filter(row => row._key !== key);
            this.selected = this.selected.filter(value => value !== key);
        },
        selectVisible() {
            this.selected = [...new Set([...this.selected, ...this.visiblePrompts.map(row => row._key)])];
        },
        removeSelected() {
            this.prompts = this.prompts.filter(row => !this.selected.includes(row._key));
            this.selected = [];
        },
    };
}

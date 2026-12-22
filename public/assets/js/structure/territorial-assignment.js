'use strict';
(() => {
    const ui = window.SicratPhase3;
    const key = item => item.type + ':' + item.id;
    const title = item => [...new Set([item.name,item.code,item.context].filter(Boolean))].join(' · ');
    const button = (label, action) => {
        const node = ui.text('button',label,'btn');
        node.type = 'button';
        node.onclick = action;
        return node;
    };
    const field = (label, control) => {
        const wrapper = ui.text('label',label);
        control.classList.add('form-input');
        wrapper.append(control);
        return wrapper;
    };
    const select = (options = {}) => {
        const control = document.createElement('select');
        for (const [value,label] of Object.entries(options)) control.add(new Option(label,value));
        return control;
    };
    const search = placeholder => {
        const input = document.createElement('input');
        Object.assign(input,{type:'search',maxLength:160,placeholder});
        return input;
    };
    const query = (path, filters = {}) => path + '?' + new URLSearchParams(
        Object.entries(filters).filter(([,value])=>value !== undefined && value !== null && value !== '')
    );

    class Assignment {
        constructor(target,{request,structure,election,rule,items = [],revision,canWrite = true}) {
            Object.assign(this,{target,request,structure,election,rule,revision,canWrite});
            this.items = new Map(items.map(item=>[key(item),item]));
            this.selected = ui.text('ul','','territory-chips');
            this.status = ui.text('p','','ux-help');
            this.status.setAttribute('role','status');
            this.reason = document.createElement('input');
            this.reason.maxLength = 500;
            this.controls = ui.text('div','','territory-controls');
            this.type = select();
            this.state = select({'':'Todas las entidades'});
            this.term = search('Clave o nombre');
            this.results = ui.text('ul','','territory-list');
            this.next = button('Siguiente',()=>this.find(this.offset + 25));
            this.previous = button('Anterior',()=>this.find(this.offset - 25));
            this.navigation = ui.text('div','','ux-actions');
            this.navigation.append(this.previous,this.next);
            this.findButton = button('Buscar territorios',()=>this.find(0));
            this.controls.append(field('Tipo',this.type),field('Entidad',this.state),field('Territorio',this.term),this.findButton);
            this.type.onchange = () => {this.resetResults();this.state.disabled = this.type.value === 'zona';};
            this.state.onchange = () => this.resetResults();
            this.term.addEventListener('keydown',event=>{
                if (event.key === 'Enter') {event.preventDefault();this.findButton.click();}
            });
            this.edits = ui.text('div');
            this.edits.append(this.controls,this.results,this.navigation,field('Motivo o justificación',this.reason));
            target.classList.add('territory');
            target.replaceChildren(this.status,this.selected,this.edits);
            this.resetResults();
            this.render();
        }

        resetResults() {
            this.findRevision = (this.findRevision || 0) + 1;
            this.results.replaceChildren();
            this.navigation.hidden = true;
        }

        setRule(rule) {
            this.rule = rule;
            this.resetResults();
            this.render();
        }

        render() {
            this.selected.replaceChildren();
            for (const [id,item] of this.items) {
                const row = ui.text('li',title(item));
                if (this.canWrite) {
                    const remove = button('Retirar',()=>{
                        this.items.delete(id);
                        this.dirty = true;
                        this.render();
                    });
                    remove.setAttribute('aria-label',`Retirar ${title(item)}`);
                    row.append(remove);
                }
                this.selected.append(row);
            }
            const invalid = (!this.rule.multiple && this.items.size > 1) ||
                [...this.items.values()].some(item=>!this.rule.types.includes(item.type));
            this.status.textContent = invalid ? 'Retira o reemplaza los territorios incompatibles antes de guardar.'
                : (!this.items.size ? (this.rule.required ? 'El nivel requiere al menos un territorio.' : 'Sin responsabilidades directas.') : '');
            this.edits.hidden = !this.canWrite;
            for (const node of [this.controls,this.results,this.navigation]) {
                if (!this.rule.enabled) node.hidden = true;
                else if (node !== this.navigation) node.hidden = false;
            }
            const current = this.type.value;
            this.type.replaceChildren(...this.rule.types.map(type=>new Option(this.catalog?.types[type] ?? this.labels[type] ?? type,type)));
            if (this.rule.types.includes(current)) this.type.value = current;
            this.state.disabled = this.type.value === 'zona';
        }

        get labels() {
            return {estado:'Estado',municipio:'Municipio',distrito_federal:'Distrito federal',
                distrito_local:'Distrito local',seccion:'Sección electoral',zona:'Zona personalizada'};
        }

        async find(offset) {
            if (!this.rule.enabled || !this.canWrite) return;
            const generation = ++this.findRevision;
            this.offset = offset;
            this.findButton.disabled = true;
            const path = `structures/${this.structure}/territorial/options`;
            const context = {mode:'editor',election:this.election};
            try {
                if (!this.catalog) {
                    this.catalog = (await this.request(query(path,context))).data;
                    this.render();
                    this.state.append(...this.catalog.states.map(state=>new Option(state.name,state.code)));
                }
                const {data} = await this.request(query(path,{
                    ...context,type:this.type.value,state:this.type.value === 'zona' ? '' : this.state.value,
                    search:this.term.value,offset,limit:25
                }));
                if (generation !== this.findRevision) return;
                this.results.replaceChildren(...data.items.map(item=>{
                    const row = ui.text('li');
                    const add = button(title(item),()=>{
                        if (!this.rule.multiple) {
                            if (this.items.size && !this.items.has(key(item)) && !window.confirm('¿Reemplazar el territorio seleccionado?')) return;
                            this.items.clear();
                        }
                        this.items.set(key(item),item);
                        this.dirty = true;
                        this.render();
                    });
                    row.append(add);
                    return row;
                }));
                if (!data.items.length) this.results.append(ui.text('li','No se encontraron territorios.'));
                this.navigation.hidden = !offset && !data.has_more;
                this.previous.disabled = !offset;
                this.next.disabled = !data.has_more;
            } catch (error) { if (generation === this.findRevision) this.status.textContent = error.message; }
            finally { this.findButton.disabled = false; }
        }

        payload(force = false) {
            if (!this.dirty && !force) return undefined;
            if (!this.canWrite) return undefined;
            if (this.rule.required && this.items.size === 0) throw new Error('Selecciona al menos un territorio para este nivel.');
            return {items:[...this.items.values()].map(({type,id})=>({type,id})),reason:this.reason.value,revision:this.revision};
        }
    }

    window.SicratTerritorialAssignment = {Assignment,key,title,button,field,select,search,query};
})();

'use strict';
(() => {
    const el=(tag,value,cls='')=>Object.assign(document.createElement(tag),{className:cls,textContent:value || ''});
    const action=(label,run)=>{
        const control = el('button',label,'btn btn-sm');
        control.type='button';
        control.onclick=()=>SicratPhase3.run(run,control);
        return control;
    };
    const paths=(structure,member)=>'structures/'+structure+(member ? '/members/'+member : '');
    async function mount(target,structure,{root=null,manage=false,list=false,openPersonCard}={}) {
        const api = window.SicratPhase3;
        const endpoint = paths(structure)+'/coordination';
        const form = el('form','','ux-actions');
        const term = Object.assign(el('input',null,'form-input'),{type:'search',placeholder:'Buscar integrante',maxLength:160});
        const board = el('div',null,'coordination-board');
        const tools = el('div',null,'ux-actions');
        const status = el('p','Consultando equipo…','ux-help');
        status.setAttribute('role','status');
        const selection = new Map();
        const shown = new Map();
        const fragment = el('section',null,'coordination-chart');
        let version, sequence=0;
        const run = work=>api.run(work);
        const query = async (member,search='',offset=0,flat=false)=>{
            const values = new URLSearchParams({limit:12,offset,search});
            if (member) values.set('member',member);
            if (flat) values.set('list','1');
            return (await api.request(endpoint+'?'+values)).data;
        };
        const description = el('p','Línea continua · Superior principal   ┄┄  Línea discontinua · Coordinación adicional','ux-help');
        const scale = Object.assign(el('input'),{type:'range',min:60,max:160,value:100,step:10});
        const zoom = el('label','Zoom ');
        scale.setAttribute('aria-label','Zoom de organigrama');
        zoom.append(scale);
        const plane = el('div',null,'coordination-plane');
        plane.append(board);
        scale.oninput=()=>{board.style.zoom=Number(scale.value)/100;};
        form.append(term,action('Buscar',()=>refresh()),action('Restablecer',()=>{term.value='';return refresh();}),zoom);
        form.onsubmit=event=>{event.preventDefault();run(refresh);};
        fragment.append(form,description,tools,status,plane);
        target.replaceChildren(fragment);
        function updateTools() {
            tools.replaceChildren();
            if (!manage || !selection.size) return;
            const selected=el('strong',selection.size+' seleccionados');
            const lookup=Object.assign(el('input',null,'form-input'),{type:'search',placeholder:'Nombre del superior'});
            const choices=el('select',null,'form-input');
            choices.setAttribute('aria-label','Superior adicional');
            const find = async(offset=0)=>{
                const data = await query(null,lookup.value,offset,true);
                choices.replaceChildren(...data.nodes.filter(row=>!selection.has(row.id))
                    .map(row=>new Option(row.name+' · '+(row.level || 'Sin nivel'),row.id)));
                next.hidden=!data.pagination.has_more;
                prev.hidden=!offset;
                next.onclick=()=>run(()=>find(offset+12));
                prev.onclick=()=>run(()=>find(offset-12));
            };
            const next=action('Siguientes',()=>{}),prev=action('Anteriores',()=>{});
            next.hidden=prev.hidden=true;
            tools.append(selected,lookup,action('Buscar superior',()=>find()),choices,prev,next,
                action('Asignar superior adicional',async ()=>{
                    if (!choices.value) throw new Error('Busca y selecciona un superior.');
                    await save('add',choices.value,[...selection.keys()]);
                }),action('Limpiar selección',()=>{
                    selection.clear();
                    board.querySelectorAll('input[type=checkbox]').forEach(check=>check.checked=false);
                    updateTools();
                }));
        }
        async function save(action,superior,members) {
            if (action==='add' && !await SicratFeedback.confirm(
                '¿Compartir la coordinación de '+members.length+' integrantes con '+(tools.querySelector('select')?.selectedOptions[0]?.text || 'este superior')+'?',{confirm:'Asignar'})) return;
            await api.request(endpoint,'PUT',{version,action,superior,members});
            selection.clear();
            updateTools();
            await refresh();
            api.message('Coordinación actualizada.');
        }
        function card(member,parent) {
            const existing = shown.get(member.id);
            if (existing) {
                const link=action('↗ '+member.name+' · Ver nodo',()=>{
                    for (let element=existing; element && element!==board; element=element.parentElement) {
                        if (!element.hidden || !element.classList.contains('coordination-children')) continue;
                        element.previousElementSibling.querySelector('[aria-expanded=false]')?.click();
                    }
                    existing.scrollIntoView({block:'nearest',inline:'nearest'});
                });
                link.classList.add('coordination-reference');
                return link;
            }
            const branch = el('section',null,'coordination-branch');
            const box = el('article',null,'coordination-node');
            box.classList.toggle('coordination-secondary',Boolean(member.additional));
            const head = el('div',null,'coordination-name');
            if (member.photo) {
                const portrait=Object.assign(el('img'),{src:homeURL+'/media/'+member.photo+'?size=thumb',loading:'lazy',alt:''});
                if (member.person && openPersonCard) {
                    const preview=action('',async ()=>{
                        await openPersonCard(member.person);
                        if (selectedPerson===member.person) showDetailPage('photos',true);
                    });
                    preview.setAttribute('aria-label','Ampliar fotografía de '+member.name);
                    preview.classList.add('gallery-portrait');
                    preview.append(portrait);
                    head.append(preview);
                } else head.append(portrait);
            }
            head.append(el('strong',member.name));
            const labels = el('div',null,'ux-help');
            labels.textContent=member.level || 'Sin nivel';
            box.append(head,labels);
            if (member.boss) box.append(el('span','Principal · '+member.boss,'ux-help'));
            if (member.territories?.length) box.append(el('p',member.territories.join(' · '),'coordination-areas'));
            const controls = el('div',null,'ux-actions');
            if (member.person && openPersonCard) controls.append(action('Ver ficha',()=>openPersonCard(member.person)));
            if (manage && member.multiple) {
                const check = Object.assign(el('input'),{type:'checkbox',checked:selection.has(member.id)});
                check.onchange=()=>{if(check.checked) selection.set(member.id,member.name); else selection.delete(member.id);updateTools();};
                const field = el('label',' Seleccionar');
                field.prepend(check); controls.append(field);
            }
            for (const link of member.shared) {
                const extra = el('div','También coordina · '+link.name,'coordination-link');
                if (manage) extra.append(action('Retirar',async ()=>{
                    if (await SicratFeedback.confirm('¿Retirar la coordinación de '+link.name+' sobre '+member.name+'?',{confirm:'Retirar'})) {
                        await save('remove',link.id,[member.id]);
                    }
                }));
                box.append(extra);
            }
            const children = el('div',null,'coordination-children');
            if (member.direct) {
                const expand = action('Ver equipo · '+member.direct,async ()=>{
                    const open = expand.getAttribute('aria-expanded')==='true';
                    children.hidden=open;
                    expand.setAttribute('aria-expanded',String(!open));
                    expand.textContent=(open ? 'Ver equipo · ' : 'Contraer · ')+member.direct;
                    if (!open && !children.childElementCount) await page(children,member.id,'',0,sequence);
                });
                expand.setAttribute('aria-expanded','false');
                controls.prepend(expand);
                box.append(el('p',member.total+' en total · '+(member.total-member.direct)+' indirectos','ux-help'));
            }
            if (member.additional) box.append(el('small','Coordinación adicional','coordination-link'));
            box.append(controls);
            branch.append(box,children);
            shown.set(member.id,box);
            return branch;
        }
        async function page(area,member,search,offset,token) {
            const data=await query(member,search,offset,list);
            if (token!==sequence || !area.isConnected) return;
            if (version!==undefined && version!==data.version) {
                selection.clear();
                updateTools();
                return refresh();
            }
            version=data.version;
            manage=manage && data.can_manage;
            if (area===board) status.textContent=data.nodes.length ? '' : 'Sin integrantes visibles.';
            for (const memberItem of data.nodes) area.append(card(memberItem,member));
            if (data.pagination.has_more) {
                const more=action('Ver más',async ()=>{
                    await page(area,member,search,offset+12,token);
                    more.remove();
                });
                area.append(more);
            }
        }
        async function refresh() {
            const token=++sequence;
            shown.clear();
            version=undefined;
            board.replaceChildren();
            status.textContent='Consultando…';
            try { await page(board,root,term.value.trim(),0,token); }
            catch (error) { if (token===sequence) status.textContent=error.message; }
        }
        await refresh();
    }

    async function context(target,person,open) {
        for (const item of person.structure?.members ?? []) {
            if (!item.active) continue;
            const section=el('section',null,'person-structure-card');
            target.append(section);
            try {
                const route=paths(item.structure,item.id);
                const {data}=await SicratPhase3.request(route+'?limit=1');
                if (!section.isConnected) return;
                section.append(el('h6',item.name),el('strong',item.level_name || 'Sin nivel'),
                    el('p','Superior principal · '+(item.responsible || 'Sin responsable directo')));
                for (const leader of data.additional) section.append(el('p','Superior adicional · '+leader.name,'coordination-link'));
                try {
                    const assignments=(await SicratPhase3.request(route+'/territorial')).data.items;
                    if (assignments.length) section.append(el('p','Responsabilidades directas · '+assignments.map(row=>row.name).join(' · ')));
                    if (data.team_count && section.isConnected) {
                        const query=paths(item.structure)+'/territorial/summary?member='+item.id+'&limit=1';
                        const {counts}=(await SicratPhase3.request(query)).data;
                        const totals=Object.entries(counts).map(([type,n])=>n.total+' '+({
                            estado:'estados',municipio:'municipios',distrito_federal:'distritos federales',
                            distrito_local:'distritos locales',seccion:'secciones',zona:'zonas'
                        }[type] || type));
                        if (totals.length && section.isConnected) section.append(el('p','Alcance territorial total · '+totals.join(' · ')));
                    }
                } catch (error) { if (![403,404].includes(error.status)) section.append(el('p','No se pudo consultar el alcance territorial.','ux-help')); }
                if (data.team_count && data.by_level?.length) {
                    section.append(el('p','Por nivel · '+data.by_level.map(row=>row.label+' ('+row.total+')').join(' · '),'ux-help'));
                }
                if (data.shared_count) {
                    section.append(el('p','También coordina · '+data.shared_count+' integrantes compartidos.','coordination-link'));
                }
                if (data.team_count) {
                    const summary = el('div',null,'coordination-summary');
                    for (const [label,value] of [['Directos',data.direct_count],['Indirectos',data.team_count-data.direct_count],['Total',data.team_count]]) {
                        const part=el('div',label);
                        part.append(el('strong',String(value)));
                        summary.append(part);
                    }
                    const tree=el('div');
                    section.append(summary,tree);
                    await mount(tree,item.structure,{root:item.id,openPersonCard:open});
                }
            } catch (error) { section.append(el('p',error.message,'ux-help')); }
        }
        if (!target.childElementCount) target.append(el('p',person.structure?.message || 'Sin estructura activa en esta elección.','ux-help'));
    }
    window.SicratCoordination = {mount,context};
})();

'use strict';

window.SicratUI = {
    tabs(root, changed = () => {}) {
        const buttons = Array.from(root.querySelectorAll('[role="tab"]'));
        const activate = async button => {
            if (button.hidden || button.disabled) return;
            buttons.forEach(item => {
                const selected = item === button;
                item.classList.toggle('active', selected);
                item.setAttribute('aria-selected', String(selected));
                item.tabIndex = selected ? 0 : -1;
                if (item.dataset.hsTab) {
                    const panel = document.querySelector(item.dataset.hsTab);
                    panel.hidden = !selected;
                    panel.classList.toggle('hidden', !selected);
                }
            });
            await changed(button);
        };
        buttons.forEach(button => {
            button.addEventListener('click', () => activate(button));
            button.addEventListener('keydown', event => {
                const visible = buttons.filter(item => !item.hidden && !item.disabled);
                let index = visible.indexOf(button);
                if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
                event.preventDefault();
                event.stopPropagation();
                if (event.key === 'Home') index = 0;
                else if (event.key === 'End') index = visible.length - 1;
                else index = (index + (event.key === 'ArrowRight' ? 1 : -1) + visible.length) % visible.length;
                visible[index].focus(); activate(visible[index]);
            });
        });
        return activate;
    },
    label(code) {
        const words = {codigo_persona:'Código de persona',f_registro:'Fecha de registro',f_nacimiento:'Fecha de nacimiento',activo:'Estado',paterno:'Apellido paterno',materno:'Apellido materno',curp_unica:'Impedir CURP repetida',clave_elector_unica:'Impedir clave de elector repetida',personas:'Personas',participaciones:'Participaciones',usuarios:'Usuarios',usuarios_accesos:'Usuarios y accesos',estructura:'Estructura',niveles:'Niveles organizacionales',permisos:'Permisos',modulos:'Módulos',aprobaciones:'Aprobaciones',archivos:'Archivos',exportaciones:'Exportaciones',notificaciones:'Notificaciones',auditoria:'Auditoría',trabajos:'Trabajos',respaldos:'Respaldos',admin:'Administración',captura:'Captura de personas',ver:'Ver',crear:'Crear',editar:'Editar',eliminar:'Eliminar',administrar:'Administrar',formar:'Incorporar integrantes',transferir:'Transferir integrantes',resolver:'Resolver',subir:'Subir',descargar:'Descargar',generar:'Generar',seleccionar:'Seleccionar',autorizar:'Autorizar',aprobar:'Aprobar',solicitar:'Solicitar',leer:'Leer',bd:'Base de datos',archivos_full:'Archivos completos',incremental:'Archivos incrementales',completo:'Base de datos y archivos',exportacion:'Exportación',respaldo:'Respaldo',restauracion:'Restauración',verificar_respaldo:'Verificar respaldo',notificacion:'Notificación',mantenimiento:'Mantenimiento',geocodificacion:'Geocodificación',personas_fotografias:'Fotografías de personas',geografia_ubicaciones:'Ubicaciones autorizadas',paquete:'Paquete de datos',pendiente:'Pendiente',ejecutando:'En proceso',reintento:'Esperando reintento',completado:'Completado',completada:'Completada',fallido:'Fallido',fallida:'Fallida',cancelado:'Cancelado',cancelada:'Cancelada',aprobada:'Aprobada',rechazada:'Rechazada',expirada:'Expirada',enviado:'Enviado',incierto:'Requiere revisión',personas_procesos:'Participación electoral',usuarios_procesos:'Accesos electorales',usuarios_tipos:'Roles',estructura_transferencias:'Transferencias',niveles_organizacionales:'Niveles organizacionales',procesos_estructura_config:'Reglas de estructura',organizaciones:'Organizaciones',procesos_electorales:'Elecciones',permisos_usuarios_tipo:'Permisos del rol',permisos_usuarios:'Excepciones por usuario',notificaciones_config:'Canales de notificación',crear_persona:'Registrar persona',editar_persona:'Editar persona',participacion:'Participación electoral',configuracion:'Configuración',prueba_fase4:'Comprobación de servicios'};
        if (words[code]) return words[code];
        const parts = String(code || '').split('.');
        if (parts.length === 2 && words[parts[0]] && words[parts[1]]) return words[parts[1]] + ' ' + words[parts[0]].toLowerCase();
        return String(code || '').replace(/[_.]/g, ' ').replace(/^./, character => character.toUpperCase());
    },
    badge(value, positive = false) {
        const badge = document.createElement('span');
        badge.className = 'ux-badge ' + (positive ? 'ux-badge-success' : 'ux-badge-neutral');
        badge.textContent = value;
        return badge;
    },
    details(target, values, business = false) {
        target.replaceChildren();
        const list = document.createElement('dl'); list.className = 'ux-description';
        Object.entries(values || {}).forEach(([key, value]) => {
            if (business && (/^(id|uuid|organizacion|proceso|usuario|persona|integrante|estructura|registro|registrado_por|editado_por)$|(_id|_uuid)$/.test(key) || (typeof value === 'string' && /^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(value)))) return;
            const label = document.createElement('dt'); label.textContent = this.label(key);
            const content = document.createElement('dd');
            if (value && typeof value === 'object') this.details(content, value, business);
            else content.textContent = value == null ? 'Sin información' : business && key === 'activo' ? (Number(value) ? 'Activo' : 'Inactivo') : typeof value === 'boolean' ? (value ? 'Sí' : 'No') : String(value);
            list.append(label, content);
        });
        target.append(list);
    }
};

Object.assign(window.SicratUI, {
    icon(name) { if(window.SicratLucide)return window.SicratLucide.icon(name);const icon=document.createElement('i');icon.setAttribute('data-lucide',name);icon.setAttribute('aria-hidden','true');return icon; },
    action(button, title, icon='eye') {
        if(button.dataset.uxIconReady)return button;
        button.dataset.uxIconReady='1';button.classList.add('ux-icon-action');button.title=title;button.setAttribute('aria-label',title);
        const label=document.createElement('span');label.className='ux-sr-only';label.textContent=title;button.replaceChildren(this.icon(icon),label);return button;
    },
    labeledAction(button,title,icon) {
        button.classList.add('ux-labeled-action');
        const label=document.createElement('span');
        label.textContent=title;
        button.replaceChildren(this.icon(icon),label);
        return button;
    },
    accordion(details,title,icon) {
        details.classList.add('ux-accordion');
        const header=details.querySelector(':scope > summary') || document.createElement('summary');
        if (!header.parentElement) details.prepend(header);
        this.labeledAction(header,title,icon);
        const chevron=this.icon('chevron-down');
        chevron.classList.add('ux-accordion-chevron');
        header.append(chevron);
        return details;
    },
    instantFormatter(timeZone,timeStyle='short') {
        const format = new Intl.DateTimeFormat('es-MX',{dateStyle:'short',timeStyle,timeZone:timeZone || 'America/Mexico_City'});
        return value => {
            const time = typeof value === 'string' && value.includes('-')
                ? new Date(value.replace(' ','T')+(/[Zz]$|[+-]\d{2}:\d{2}$/.test(value) ? '' : 'Z')).getTime() : Number(value)*1000;
            return value == null || !Number.isFinite(time) ? '—' : format.format(time);
        };
    },
    civilInputFormatter(timeZone) {
        const format = new Intl.DateTimeFormat('en-CA', {timeZone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
        return instant => {
            const parts = Object.fromEntries(format.formatToParts(instant).map(({type,value}) => [type,value]));
            return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
        };
    },
    metric(label, value, icon, tone) {
        const card = document.createElement('div');
        card.className = 'card ux-metric';
        if (tone) card.dataset.tone = tone;
        const heading = document.createElement('p');
        heading.className = 'ux-metric-heading';
        const title = document.createElement('span');
        title.textContent = label;
        const badge = document.createElement('span');
        badge.className = 'ux-metric-icon';
        badge.append(this.icon(icon));
        heading.append(title, badge);
        const number = document.createElement('strong');
        number.className = 'ux-metric-value';
        number.textContent = value;
        card.append(heading, number);
        return card;
    },
    viewMenu(button,menu,changed) {
        const toggle=this.action(button,'Cambiar vista','layout-grid');
        const options=[...menu.querySelectorAll('[role=menuitemradio]')];
        const show=(open,focus=true)=>{
            menu.hidden=!open;
            toggle.setAttribute('aria-expanded',String(open));
            if(focus) (open ? options.find(option=>option.getAttribute('aria-checked')==='true') || options[0] : toggle).focus();
        };
        toggle.addEventListener('click',()=>show(menu.hidden));
        toggle.addEventListener('keydown',event=>{
            if(!['ArrowUp','ArrowDown'].includes(event.key)) return;
            event.preventDefault();
            show(true);
        });
        options.forEach((option,index)=>{
            option.tabIndex=-1;
            option.addEventListener('click',()=>{
                show(false);
                if(option.getAttribute('aria-checked')==='true') return;
                options.forEach(item=>item.setAttribute('aria-checked',String(item===option)));
                changed(option,index);
            });
            option.addEventListener('keydown',event=>{
                if(!['ArrowUp','ArrowDown','Home','End','Escape'].includes(event.key)) return;
                event.preventDefault();
                if(event.key==='Escape'){show(false);return;}
                const next=event.key==='Home' ? 0 : event.key==='End' ? options.length-1
                    : (index+(event.key==='ArrowDown' ? 1 : -1)+options.length)%options.length;
                options[next].focus();
            });
        });
        const outside=event=>{if(!menu.hidden && !toggle.parentElement.contains(event.target)) show(false,false);};
        document.addEventListener('pointerdown',outside);
        document.addEventListener('focusin',outside);
    },
    layoutFields(container) {
        const children=Array.from(container.children);
        children.forEach(child=>{if(child.dataset.uxAutoWide){child.classList.remove('ux-full');delete child.dataset.uxAutoWide;}});
        let single=null;const finish=()=>{if(single){single.classList.add('ux-full');single.dataset.uxAutoWide='1';single=null;}};
        children.forEach(child=>{
            if(child.hidden || child.classList.contains('hidden'))return;
            if(child.tagName==='LABEL' && !child.classList.contains('ux-full') && !child.querySelector('textarea'))single=single ? null : child;
            else finish();
        });finish();
    },
    dialog(dialog) {
        if(dialog.classList.contains('ux-chat-conversation'))return;
        dialog.classList.add('ux-dialog');
        dialog.classList.toggle('ux-dialog-compact',/^Exportar/i.test(dialog.querySelector('h6,h5,h2')?.textContent || ''));
        dialog.querySelectorAll('[data-close]').forEach(button=>{
            if(button.dataset.uxCloseReady)return;
            button.dataset.uxCloseReady='1';button.type='button';button.classList.add('ux-modal-close');this.action(button,'Cerrar diálogo','x');
            let header=dialog.querySelector('.ux-modal-header');
            if(!header){header=document.createElement('div');header.className='ux-modal-header';const heading=dialog.querySelector('h6,h5,h2');dialog.insertBefore(header,dialog.firstChild);if(heading)header.append(heading);}
            header.append(button);
        });
        dialog.querySelectorAll('form').forEach(form=>{
            if(form.classList.contains('ux-inline-form'))return;
            form.classList.add('ux-modal-form');
            const submits=Array.from(form.querySelectorAll('button[type=submit],button:not([type])')).filter(button=>button.closest('form')===form);
            submits.forEach(button=>{
                if(button.closest('.ux-modal-footer'))return;
                let footer=form.querySelector(':scope > .ux-modal-footer');
                if(!footer){footer=document.createElement('div');footer.className='ux-modal-footer';const cancel=document.createElement('button');cancel.type='button';cancel.className='btn';cancel.textContent='Cancelar';cancel.addEventListener('click',()=>dialog.close());footer.append(cancel);form.append(footer);}
                footer.append(button);
            });
            form.querySelectorAll(':scope > .ux-actions:empty').forEach(actions=>actions.remove());
        });
        dialog.querySelectorAll('.ux-modal-form,.op-form-fields,.ux-form-grid').forEach(container=>this.layoutFields(container));
    },
    recordLabel(row) {
        const code=row.codigo_persona || row.code || '';
        const name=row.nombre || row.name || row.titulo || '';
        return row.label || [code,name].filter(Boolean).join(' · ') || 'Registro seleccionado';
    },
    selectionPanel(target,render,{key='value',top=target.scrollTop,restoreScroll=true,focus=''}={}) {
        const attribute = 'data-'+key;
        const active = target.contains(document.activeElement) && document.activeElement.closest('['+attribute+']')?.getAttribute(attribute);
        render();
        if (restoreScroll) target.scrollTop = top;
        if (active) target.querySelector('['+attribute+'="'+CSS.escape(active)+'"]'+focus)?.focus({preventScroll:true});
    },
    selectionTable(target,{rows,selected=new Set(),multiple=false,choose,actions=null,label='Registros disponibles'}) {
        target.replaceChildren();target.classList.add('ux-selection-scroll');
        if(!rows.length){const empty=document.createElement('p');empty.className='ux-help';empty.textContent='No hay coincidencias.';target.append(empty);return;}
        const table=document.createElement('table');table.className='ux-selection-table';table.setAttribute('role','grid');table.setAttribute('aria-label',label);table.setAttribute('aria-multiselectable',String(multiple));
        const head=table.createTHead().insertRow();['Seleccionar','Registro',...(actions?['Opciones']:[])].forEach((title,index)=>{const th=document.createElement('th');th.scope='col';th.textContent=title;if(!index){th.className='ux-selection-mark';th.textContent='';const accessible=document.createElement('span');accessible.className='ux-sr-only';accessible.textContent=title;th.append(accessible);}head.append(th);});
        const body=table.createTBody();
        rows.forEach((row,index)=>{
            const value=row.value ?? row.uuid ?? row.id;const name=this.recordLabel(row);const line=body.insertRow();line.dataset.value=value;line.tabIndex=index===0?0:-1;line.setAttribute('aria-selected',String(selected.has(value)));line.className='ux-selection-row';
            const mark=line.insertCell();mark.className='ux-selection-mark';const input=document.createElement('input');input.type=multiple?'checkbox':'radio';input.checked=selected.has(value);input.tabIndex=-1;input.setAttribute('aria-label','Seleccionar '+name);mark.append(input);
            const info=line.insertCell();info.append(document.createTextNode(name));
            if(row.detail){const detail=document.createElement('small');detail.className='ux-selection-detail';detail.textContent=row.detail;info.append(detail);}
            if(actions){const cell=line.insertCell();cell.className='ux-selection-actions';actions(cell,row);}
            const activate=async()=>{await choose({...row,value,label:name});};
            line.addEventListener('click',event=>{if(event.target.closest('button,a,select,textarea'))return;event.preventDefault();window.SicratFeedback.guard(activate)();});
            line.addEventListener('keydown',event=>{
                if(event.target!==line)return;
                if(['Enter',' '].includes(event.key)){event.preventDefault();window.SicratFeedback.guard(activate)();return;}
                if(!['ArrowDown','ArrowUp','Home','End'].includes(event.key))return;
                event.preventDefault();const lines=[...body.rows];const next=event.key==='Home'?0:event.key==='End'?lines.length-1:Math.max(0,Math.min(lines.length-1,index+(event.key==='ArrowDown'?1:-1)));lines.forEach(item=>item.tabIndex=-1);lines[next].tabIndex=0;lines[next].focus();
            });
        });target.append(table);
    },
    async entitySelector({title,selected,load,choose,compact=false}) {
        const dialog=document.createElement('dialog');dialog.className='ux-entity-selector';
        if(compact) dialog.classList.add('ux-entity-selector-compact');
        const header=document.createElement('div');const heading=document.createElement('h6');heading.textContent=title;const close=document.createElement('button');close.type='button';close.className='btn';close.dataset.close='entity-selector';close.textContent='Cerrar';close.addEventListener('click',()=>dialog.close());header.append(heading,close);
        const form=document.createElement('form');form.className='ux-inline-form ux-search-row';const search=document.createElement('input');search.type='search';search.className='form-input';search.placeholder='Buscar por nombre o código';search.setAttribute('aria-label',search.placeholder);const find=document.createElement('button');find.type='submit';find.className='btn';find.textContent='Buscar';if(compact) this.labeledAction(find,'Buscar','search');form.append(search,find);
        const list=document.createElement('div');list.className='ux-selector-results';const pager=document.createElement('div');pager.className='ux-pagination';let offset=0,nonce=0;
        const refresh=async()=>{const request=++nonce;list.textContent='Cargando…';const data=await load(search.value,offset);if(request!==nonce || !dialog.open)return;list.replaceChildren();if(!data.rows.length)list.textContent='No hay coincidencias.';
            this.selectionTable(list,{rows:data.rows,selected:new Set([selected]),label:title,choose:async row=>{await choose(row);dialog.close();}});
            pager.replaceChildren();pager.hidden=!offset && !data.pagination.has_more;const previous=document.createElement('button');previous.type='button';previous.className='btn';previous.textContent='Anterior';previous.disabled=!offset;previous.addEventListener('click',window.SicratFeedback.guard(async()=>{offset=Math.max(0,offset-25);await refresh();}));const next=document.createElement('button');next.type='button';next.className='btn';next.textContent='Siguiente';next.disabled=!data.pagination.has_more;next.addEventListener('click',window.SicratFeedback.guard(async()=>{offset+=25;await refresh();}));const page=document.createElement('span');page.textContent='Página '+(offset/25+1);pager.append(previous,page,next);
        };
        let timer;search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>{offset=0;window.SicratFeedback.guard(refresh)();},300);});dialog.addEventListener('close',()=>clearTimeout(timer),{once:true});
        form.addEventListener('submit',window.SicratFeedback.guard(async()=>{offset=0;await refresh();}));dialog.append(header,form,list,pager);document.querySelector('main').append(dialog);dialog.addEventListener('close',()=>{nonce++;dialog.remove();},{once:true});this.dialog(dialog);dialog.showModal();search.focus();await refresh();
    },
    electionChoices(target, choices, selected=[]) {
        target.replaceChildren();target.classList.add('ux-choice-list');
        const ids=selected.length ? selected : choices.length===1 ? [choices[0].id] : [];
        choices.forEach(choice=>{const label=document.createElement('label');label.className='ux-choice';const input=document.createElement('input');input.type='checkbox';input.value=choice.id;input.checked=ids.includes(choice.id);const text=document.createElement('span');text.textContent=choice.name || choice.process;label.append(this.icon('vote'),text,input);target.append(label);});
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const prepare = root => {
        root.querySelectorAll('input[placeholder], textarea[placeholder]').forEach(field => {
            if (field.type === 'hidden' || field.hasAttribute('aria-label') || field.closest('label') || (field.id && document.querySelector('label[for="' + field.id + '"]'))) return;
            if (!field.id) field.id = 'ux-field-' + (++prepare.sequence);
            const label = document.createElement('label'); label.htmlFor = field.id;
            label.className = 'ux-field-label'; label.textContent = field.placeholder;
            field.before(label);
        });
        root.querySelectorAll('dialog').forEach(dialog => {
            window.SicratUI.dialog(dialog);
            if (dialog.hasAttribute('aria-label') || dialog.hasAttribute('aria-labelledby')) return;
            const heading = dialog.querySelector('h6,h5,h2');
            if (heading) { if (!heading.id) heading.id = dialog.id + '-title'; dialog.setAttribute('aria-labelledby', heading.id); }
            else dialog.setAttribute('aria-label', 'Detalles y acciones');
        });
        root.querySelectorAll('thead th:not([scope])').forEach(header => header.setAttribute('scope', 'col'));
        root.querySelectorAll('table > thead > tr > th:last-child').forEach(header => {
            if (/^Acci[oó]n(?:es)?$/i.test(header.textContent.trim())) header.classList.add('ux-table-actions');
        });
        root.querySelectorAll('details[data-accordion-icon]').forEach(details => {
            if (details.classList.contains('ux-accordion')) return;
            window.SicratUI.accordion(details,details.querySelector('summary').textContent.trim(),details.dataset.accordionIcon);
        });
        root.querySelectorAll('table .btn').forEach(button=>{
            const title=button.textContent.trim();const icon=/^editar$/i.test(title) ? 'pencil' : /^eliminar$/i.test(title) ? 'trash-2' : /^(ver detalle|abrir|ver \/ comparar|consultar)$/i.test(title) ? 'eye' : null;
            if(icon)window.SicratUI.action(button,title,icon);
        });
    };
    prepare.sequence = 0;
    prepare(document);
    const menu = document.getElementById('app-menu');
    const toggle = document.getElementById('button-toggle-menu');
    if (menu && toggle) {
        const state = () => {
            const floating = ['offcanvas','hidden'].includes(document.documentElement.getAttribute('data-sidenav-size'));
            menu.inert = floating && !document.documentElement.classList.contains('sidenav-enable');
            toggle.setAttribute('aria-expanded', String(!menu.inert));
            toggle.setAttribute('aria-controls', 'app-menu');
        };
        state();
        new MutationObserver(state).observe(document.documentElement, {attributes:true,attributeFilter:['class','data-sidenav-size']});
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !menu.inert && document.documentElement.getAttribute('data-sidenav-size') === 'offcanvas') {
                document.getElementById('custom-backdrop')?.click(); toggle.focus();
            }
        });
    }
    new MutationObserver(records => {
        records.forEach(record => record.addedNodes.forEach(node => { if (node.nodeType === 1 && node.namespaceURI!=='http://www.w3.org/2000/svg') {const dialog=node.closest('dialog');if(dialog)window.SicratUI.dialog(dialog);prepare(node.parentElement || node);} }));
    }).observe(document.querySelector('main') || document.body, {childList: true, subtree: true});
});

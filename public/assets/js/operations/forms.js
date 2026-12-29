'use strict';

window.SicratOperationForms = {
	day() { return this.now().slice(0,10); },
	now() { return window.SicratUI.civilInputFormatter(document.documentElement.dataset.appTimezone)(new Date()); },
	recordLocation(app,target,row=null) {
        if (!window.SicratMaps || !window.SicratEventMaps) {
            app.field(app.section(target,'Ubicación física (opcional)'),'place','Referencia física del lugar','text',row?.lugar || '');
            return {value:()=>({})};
        }
        const action=row ? 'editar' : 'crear';
        const chooser=window.SicratEventMaps.location(app,target,row?.site,{sites:'operations/records/'+app.entity+'/sites?action='+action,
            title:app.entity==='interacciones' ? 'Lugar de la actividad' : 'Lugar del problema reportado'});
        const fields=chooser.fields;
        const reference=app.field(fields,'place','Referencia física del lugar','text',row?.lugar || '');
        fields.prepend(reference.closest('label'));
        const publicSite=app.check(fields,'public_site','El punto manual o GPS identifica un lugar público');
        const approximate=app.check(fields,'approximate','El punto seleccionado es aproximado');
        const verified=row?.site?.verificacion_ubicacion==='verificada' || row?.site?.origen_ubicacion==='catalogo';
        const replace=verified ? app.check(fields,'replace_verified','Confirmo el reemplazo o retiro de la ubicación verificada') : null;
        return {value:()=>{
            const change=chooser.value();
            if (change.location) change.location.approximate=approximate.checked ? 1 : 0;
            return {...change,public_site:publicSite.checked ? 1 : 0,replace_verified:replace?.checked ? 1 : 0};
        }};
    },
    async provenance(app,target,row=null) {
        const box=app.section(target,'Procedencia territorial agregada (opcional)',
            'Registra el municipio declarado para las estadísticas. Este dato se captura independientemente del lugar del problema.');
        const saved=row?.origin_municipality;
        return app.picker(box,'Municipio declarado','operations/records/'+app.entity+'/municipalities?action='+(row ? 'editar' : 'crear'),
            false,saved ? [{uuid:saved.id,label:saved.nombre}] : []);
    },
    async interaction(app,target) {
		const person=await app.personPicker(app.section(target,'Persona'),'Persona','crear',false,app.initialPerson || [],true);
		const dataFields=app.section(target,'Datos de la interacción');
		const options=await app.api('operations/records/interacciones/create-options');
        app.field(dataFields,'type','Tipo de interacción','select','VISITA',true,Object.fromEntries(options.types.map(type=>[type.id,type.nombre])));
        const date=app.field(dataFields,'date','Fecha y hora de la actividad','datetime-local',options.now,true);
        date.step='1';
		app.field(dataFields,'result','Resultado','text','',true).closest('label').classList.add('ux-full');
		app.field(dataFields,'notes','Notas y contexto','textarea').closest('label').classList.add('ux-full');
		const capabilities=await app.api('operations/capabilities');
		const elections=await app.picker(app.section(target,'Elecciones relacionadas'),'Elecciones relacionadas','operations/interaction-elections',true,capabilities.election ? [{uuid:capabilities.election.uuid,label:capabilities.election.nombre}] : [],false,'choices');
		let task=null,item=null,complete=null;
		if (app.can('tareas.ver') && app.moduleEnabled('tareas_metas')) {
			const related=app.section(target,'Vincular a una tarea (opcional)','Selecciona una tarea si esta interacción corresponde a una asignación pendiente.');
			task=await app.picker(related,'Tarea','operations/tareas'); item=app.field(related,'task_item','Asignación o subtarea','select','',false,{'':'Selecciona una tarea primero'});
			complete=app.check(related,'complete_task','Marcar la asignación relacionada como completada');
			complete.closest('label').hidden=!app.can('tareas.completar');complete.disabled=!app.can('tareas.completar');
			task.select.addEventListener('change',app.guard(async()=>{item.replaceChildren();window.SicratPhase3.option(item,'','Selecciona la asignación');if(!task.values())return;const result=await app.api('operations/tareas/'+task.values()+'/items?limit=100');result.rows.forEach(row=>window.SicratPhase3.option(item,row.uuid,(row.persona_nombre || row.titulo || 'Asignación')+' · '+app.label(row.estado)));}));
		}
		const location=this.recordLocation(app,target);
        return form=>({...app.values(form),...location.value(),person:person.values(),processes:elections.values(),task:task?.values() || '',task_item:item?.value || '',complete_task:complete?.checked && !complete.disabled ? 1 : 0});
	},
	questions(app,target,definitions = []) {
		const container=app.text('div','','ux-full'); target.append(container); const editors=[]; let sequence=0;
		const add=question=> {
			const section=window.SicratUI.accordion(app.text('details','','op-question ux-section'),question?.title || 'Pregunta nueva','list-checks');
            section.open=!question;
            const box=app.text('div','','op-form-fields');
            section.append(box);
            let key=question?.key;
            if (!key) {do {key='q'+(++sequence);} while (editors.some(item=>item.key===key));}
			const title=app.field(box,'question_title','Pregunta','text',question?.title || '',true);title.maxLength=500;
			const type=app.field(box,'question_type','Tipo','select',question?.type || 'TEXTO',true,{TEXTO:'Texto breve',TEXTO_LARGO:'Texto largo',NUMERO:'Número',SI_NO:'Sí / No',SELECCION_UNICA:'Una opción',SELECCION_MULTIPLE:'Varias opciones',ESCALA:'Escala',FECHA:'Fecha'});
			const required=app.check(box,'question_required','Respuesta obligatoria',!!Number(question?.required));
			const options=app.field(box,'question_options','Opciones: una por línea','textarea',(question?.options || []).map(option=>option.label).join('\n'));
			const minimum=app.field(box,'question_min','Valor mínimo','number',question?.config?.min ?? 1); const maximum=app.field(box,'question_max','Valor máximo','number',question?.config?.max ?? 5);
			const when=app.field(box,'condition_question','Mostrar cuando una pregunta anterior coincida','select',question?.config?.when?.question || '',false,{'':'Siempre'});const originalEquals=question?.config?.when?.equals;const equals=app.field(box,'condition_value','Respuesta que debe coincidir','text',typeof originalEquals==='boolean' ? originalEquals ? 'Sí' : 'No' : originalEquals ?? '');
			const editor={key,box,section,title,type,required,options,minimum,maximum,when,equals,original:question}; editors.push(editor);
			function updateTypes() { const choices=['SELECCION_UNICA','SELECCION_MULTIPLE'].includes(type.value);options.closest('label').hidden=!choices;options.disabled=!choices;const numeric=['NUMERO','ESCALA'].includes(type.value);minimum.closest('label').hidden=!numeric;maximum.closest('label').hidden=!numeric;minimum.disabled=maximum.disabled=!numeric;equals.closest('label').hidden=!when.value;equals.disabled=!when.value; }
			function conditions() { editors.forEach((item,index)=> { const selected=item.when.value; item.when.replaceChildren();window.SicratPhase3.option(item.when,'','Siempre');editors.slice(0,index).forEach((previous,position)=>window.SicratPhase3.option(item.when,previous.key,previous.title.value || 'Pregunta '+(position+1),previous.key===selected));item.equals.closest('label').hidden=!item.when.value;item.equals.disabled=!item.when.value; }); }
			type.addEventListener('change',updateTypes);when.addEventListener('change',updateTypes);title.addEventListener('change',()=>{conditions();const summary=section.querySelector('summary');const text=summary.querySelector('span');if(text)text.textContent=title.value || 'Pregunta nueva';});
			const tools=app.text('div','','ux-actions ux-full');
            const move=delta=>{
                const index=editors.indexOf(editor),next=index+delta;
                if (next<0 || next>=editors.length) return;
                const other=editors[next];
                [editors[index],editors[next]]=[other,editor];
                if (editors.some((item,position)=>item.when.value && !editors.slice(0,position).some(previous=>previous.key===item.when.value))) {
                    [editors[index],editors[next]]=[editor,other];
                    throw new Error('Conserva las preguntas condicionadas después de la pregunta que las activa.');
                }
                if (delta<0) other.section.before(section);
                else other.section.after(section);
                conditions();
                section.querySelector('summary').focus();
            };
            for (const [caption,icon,work] of [['Subir pregunta','arrow-up',()=>move(-1)],['Bajar pregunta','arrow-down',()=>move(1)],
                ['Quitar pregunta','trash-2',()=>{section.remove();editors.splice(editors.indexOf(editor),1);conditions();}]]) {
                tools.append(window.SicratUI.action(app.button(caption,work),caption,icon));
            }
            box.append(tools);
            container.append(section); conditions(); updateTypes(); if (question?.config?.when?.question) when.value=question.config.when.question; updateTypes();
		};
		definitions.forEach(question=>{sequence++;add(question);}); if (!definitions.length) add(null);
		target.append(window.SicratUI.labeledAction(app.button('Agregar pregunta',()=>{if(editors.length>=100)throw new Error('Máximo cien preguntas.');add(null);editors.at(-1).title.focus();}),'Agregar pregunta','plus'));
		return ()=>editors.map(editor=>{
			const config={}; if (['NUMERO','ESCALA'].includes(editor.type.value)) { config.min=Number(editor.minimum.value);config.max=Number(editor.maximum.value); }
			if (editor.when.value) { const previous=editors.find(item=>item.key===editor.when.value);let expected=editor.equals.value;if(previous.type.value==='SI_NO' && ['sí','si','no'].includes(expected.toLowerCase()))expected=expected.toLowerCase()==='no' ? 0 : 1;const choices=previous.options.value.split('\n').map(value=>value.trim()).filter(Boolean);const position=choices.indexOf(String(expected));config.when={question:editor.when.value,equals:position>=0 ? (previous.original?.options[position]?.value || String(position+1)) : expected}; }
			const options=['SELECCION_UNICA','SELECCION_MULTIPLE'].includes(editor.type.value) ? editor.options.value.split('\n').map(value=>value.trim()).filter(Boolean).map((label,index)=>({label,value:editor.original?.options[index]?.value || String(index+1)})) : [];
			return {key:editor.key,title:editor.title.value,type:editor.type.value,required:editor.required.checked ? 1 : 0,config,options};
		});
	},
	async survey(app,target,row = null) {
		app.field(target,'title','Nombre de la encuesta','text',row?.encuesta || '',true); app.field(target,'description','Descripción','textarea',row?.descripcion || '').maxLength=500;
		const privacy=app.field(target,'privacy','Privacidad','select',row?.privacidad || 'identificada',true,
            {identificada:'Administrativa identificada',anonima:'Administrativa anónima',...(row?.privacidad==='historica' ? {historica:'Histórica agregada'} : {})});
        app.field(target,'objective','Objetivo de capturas (opcional)','number',row?.objetivo || '').min='1';
        app.field(target,'start','Inicio de aplicación','datetime-local',row?.inicio?.replace(' ','T') || '');app.field(target,'end','Fin de aplicación','datetime-local',row?.fin?.replace(' ','T') || '');
		const frequency=app.field(target,'frequency','Frecuencia por persona','select',row?.frecuencia || 'unica',true,{unica:'Una sola vez',multiple:'Varias veces con intervalo'});frequency.closest('label').classList.add('ux-full');const interval=app.field(target,'interval','Cada cuánto','number',row?.intervalo || 1);interval.min='1';interval.max='1000';
		const unit=app.field(target,'unit','Unidad del intervalo','select',row?.unidad || 'dias',false,{horas:'Horas',dias:'Días',semanas:'Semanas',meses:'Meses'});
		const toggle=()=>{interval.disabled=unit.disabled=frequency.value!=='multiple' || privacy.value==='anonima';interval.closest('label').hidden=unit.closest('label').hidden=frequency.value!=='multiple' || privacy.value==='anonima';};frequency.addEventListener('change',toggle);privacy.addEventListener('change',()=>{if (privacy.value==='anonima') frequency.value='multiple';toggle();});toggle();
		const questions=this.questions(app,app.section(target,'Preguntas','Las respuestas conservarán esta versión. Las condiciones usan una pregunta anterior; para opciones puedes escribir su etiqueta.'),row?.questions || []);
		return form=>({...app.values(form),...(privacy.value==='anonima' ? {frequency:'multiple',interval:1,unit:'dias'} : {}),questions:questions()});
	},
	async task(app,target) {
		const general=app.section(target,'Datos generales'),assignment=app.section(target,'Asignación'),evidence=app.section(target,'Validación y evidencias');
		app.field(general,'title','Título de la tarea','text','',true);app.field(general,'description','Descripción','textarea');
		const mode=app.field(general,'mode','Modalidad','select','individual',true,{individual:'Asignación individual a varias personas',colaborativa:'Tarea colaborativa con subtareas'});
		app.field(general,'priority','Prioridad','select','NORMAL',true,{BAJA:'Baja',NORMAL:'Normal',ALTA:'Alta',URGENTE:'Urgente'});app.field(general,'start','Fecha de inicio','datetime-local',this.now(),true);app.field(general,'deadline','Fecha límite','datetime-local');
		const assignments=await app.personPicker(assignment,'Personas asignadas','crear',true,app.initialPerson || []); const subtaskSection=app.section(assignment,'Subtareas','Cada subtarea conserva su propio estado.');const subtasks=[];
		const add=async()=>{const box=app.text('div','','op-question op-form-fields ux-full');subtaskSection.append(box);const title=app.field(box,'subtask_title','Título de subtarea','text','',true);const person=await app.personPicker(box,'Responsable de subtarea','crear');subtasks.push({box,title,person});box.append(app.button('Quitar subtarea',()=>{box.remove();subtasks.splice(subtasks.findIndex(item=>item.box===box),1);}));};
		subtaskSection.append(app.button('Agregar subtarea',async()=>{if(subtasks.length>=100)throw new Error('Máximo cien subtareas.');await add();}));
		const toggle=()=>{assignments.box.hidden=mode.value!=='individual';assignments.select.disabled=mode.value!=='individual';subtaskSection.parentElement.hidden=mode.value!=='colaborativa';subtasks.forEach(item=>item.title.disabled=mode.value!=='colaborativa');};mode.addEventListener('change',app.guard(async()=>{if(mode.value==='colaborativa' && !subtasks.length)await add();toggle();}));toggle();
		const validation=app.check(evidence,'validation','Requiere validación para considerarse completada');app.check(evidence,'allow_pdf','Permitir documentos PDF como evidencia');
		const approver=await app.picker(evidence,'Persona que autoriza la finalización (opcional)','operations/tareas/approvers?action=crear');
		const recurrence=app.section(target,'Recurrencia opcional','El sistema repetirá la tarea durante el periodo indicado.');const recurrent=app.check(recurrence,'recurrent','Repetir esta tarea');app.field(recurrence,'recurrence_frequency','Frecuencia','select','semanal',false,{diario:'Diaria',semanal:'Semanal',mensual:'Mensual'});const every=app.field(recurrence,'recurrence_every','Cada cuántos periodos','number','1');every.min='1';every.max='31';const until=app.field(recurrence,'recurrence_until','Repetir hasta','date');
		recurrent.addEventListener('change',()=>until.required=recurrent.checked);
		const entities={'':'Sin relación',personas:'Persona'};['eventos','peticiones','incidencias','interacciones'].forEach(entity=>{const module={eventos:'eventos',peticiones:'peticiones_incidencias',incidencias:'peticiones_incidencias',interacciones:'interacciones'}[entity];if(app.can(entity+'.ver') && app.moduleEnabled(module))entities[entity]=app.label(entity);});
		const relationship=app.section(target,'Relación con otro registro (opcional)');const relatedType=app.field(relationship,'related_entity','Registro relacionado opcional','select',app.initialPerson?.length ? 'personas' : '',false,entities);const relatedBox=app.text('div','','ux-full');relationship.append(relatedBox);let related=null;
		async function selectRelated(initial=[]) {
			relatedBox.replaceChildren();
			related=null;
			if(!relatedType.value)return;
			related=relatedType.value==='personas'
				? await app.personPicker(relatedBox,'Persona relacionada','crear',false,initial)
				: await app.picker(relatedBox,'Registro relacionado','operations/'+relatedType.value);
		}
		if (app.initialPerson?.length) await selectRelated(app.initialPerson);
		relatedType.addEventListener('change',app.guard(()=>selectRelated()));
		return form=>{const data=app.values(form);return {...data,validation:validation.checked ? 1 : 0,approver:approver.values(),allow_pdf:form.elements.allow_pdf.checked ? 1 : 0,related_entity:relatedType.value,related_record:related?.values() || '',assignees:mode.value==='individual' ? assignments.values() : [],subtasks:mode.value==='colaborativa' ? subtasks.map(item=>({title:item.title.value,person:item.person.values()})) : [],recurrence:recurrent.checked ? {frequency:data.recurrence_frequency,every:Number(data.recurrence_every),until:until.value} : null};};
	},
	async goal(app,target,row = null) {
		app.field(target,'title','Nombre de la meta','text',row?.titulo || '',true);app.field(target,'description','Descripción','textarea',row?.descripcion || '').maxLength=500;const origin=app.field(target,'origin','Origen del avance','select',row?.origen || 'manual',true,{manual:'Captura manual',automatica:'Datos reales del sistema'});app.field(target,'mode','Responsabilidad','select','individual',true,{individual:'Individual',equipo:'Equipo a cargo',general:'General con distribución'});
		const responsible=await app.personPicker(target,'Responsable','crear',false,app.initialPerson || []);const quantity=app.field(target,'quantity','Objetivo','number','',true);quantity.min='1';
		app.field(target,'start','Inicio del periodo','date',row?.fecha_inicio || this.day(),true);app.field(target,'end','Fin del periodo','date',row?.fecha_fin || '',true);
		const manual=app.field(target,'manual_indicator','Unidad del indicador manual','text',row?.indicador || 'Gestiones',true);manual.maxLength=40;
		const indicators=await app.api('operations/indicators');const automatic=app.field(target,'automatic_indicator','Indicador automático','select',row?.indicador || indicators[0]?.code || '',true,Object.fromEntries(indicators.map(item=>[item.code,item.label])));
		const toggle=()=>{manual.closest('label').hidden=origin.value!=='manual';manual.disabled=origin.value!=='manual';automatic.closest('label').hidden=origin.value!=='automatica';automatic.disabled=origin.value!=='automatica';};origin.addEventListener('change',toggle);toggle();
		const parent=await app.picker(target,'Meta padre opcional','operations/metas',false,row ? [{uuid:row.uuid,label:row.titulo}] : []);
		return form=>({...app.values(form),responsible:responsible.values(),parent:parent.values(),indicator:origin.value==='manual' ? manual.value : automatic.value});
	},
	async event(app,target) {
		app.field(target,'title','Nombre del evento o actividad','text','',true);const type=await app.picker(target,'Tipo de evento','operations/event-types?active=1',false,[],true);app.field(target,'description','Descripción','textarea');app.field(target,'start','Fecha y hora de inicio','datetime-local',app.events?.localNow() || this.now(),true);app.field(target,'end','Fin','datetime-local');app.field(target,'place','Lugar','text');
		const mode=app.field(target,'attendance','Seguimiento de participantes','select','individual',true,{individual:'Personas o invitados individuales',agregado:'Sólo conteo agregado',ninguno:'Sin control de participantes'});const external=app.check(target,'external','Permitir invitados externos');const qr=app.check(target,'qr','Habilitar QR opcional de asistencia');
		const administrative=app.check(target,'administrative','Evento administrativo o comunitario autorizado para importar asistencia');
        const held=app.field(target,'held','¿Ya se realizó este evento histórico?','select','0',false,
            {'0':'Dejar pendiente de cierre','1':'Sí, registrar como Finalizado'});
        const checkDate=()=>{
            const deadline=target.querySelector('[name=end]').value || target.querySelector('[name=start]').value;
            held.disabled=!deadline || deadline>(app.events?.localNow() || this.now()) || !app.can('eventos.editar');
            held.closest('label').hidden=held.disabled;
            if (held.disabled) held.value='0';
        };
        target.addEventListener('input',checkDate);
        checkDate();
        const toggle=()=>{
            external.disabled=qr.disabled=administrative.disabled=mode.value!=='individual';
            administrative.closest('label').hidden=administrative.disabled;
        };
        mode.addEventListener('change',toggle);toggle();
        const location=window.SicratEventMaps?.location(app,target);
		const responsibles=await app.personPicker(target,'Responsables del evento','crear',true);app.field(target,'notes','Notas','textarea');
		return form=>({...app.values(form),...location?.value(),administrative:Number(administrative.checked && !administrative.disabled),type:type.values(),responsibles:responsibles.values(),external:external.checked && !external.disabled ? 1 : 0,qr:qr.checked && !qr.disabled ? 1 : 0});
	},
	async caseRecord(app,target) {
		const parties=app.section(target,app.entity==='peticiones' ? 'Solicitante' : 'Persona relacionada');
		const person=await app.personPicker(parties,app.entity==='peticiones' ? 'Persona solicitante' : 'Persona relacionada','crear',false,app.initialPerson || []);let external=null,name=null,contact=null;
		if (app.entity==='peticiones') { external=app.check(parties,'external','El solicitante es externo a SICRAT');name=app.field(parties,'external_name','Nombre del solicitante externo','text');contact=app.field(parties,'external_contact','Contacto del solicitante','text');const toggle=()=>{person.box.hidden=external.checked;person.select.disabled=external.checked;name.closest('label').hidden=contact.closest('label').hidden=!external.checked;name.required=external.checked;name.disabled=contact.disabled=!external.checked;};external.addEventListener('change',toggle);toggle(); }
		const detail=app.section(target,app.entity==='peticiones' ? 'Datos de la petición' : 'Datos de la incidencia');
		const category=await app.picker(detail,'Categoría','operations/case-categories/'+app.entity+'?active=1',false,[],true);
		app.field(detail,'title','Asunto','text').maxLength=180;
        app.field(detail,'description',app.entity==='peticiones' ? 'Solicitud' : 'Problema reportado','textarea','',true).closest('label').classList.add('ux-full');
		const options=await app.api('operations/records/'+app.entity+'/create-options');
        const active=items=>Object.fromEntries(items.filter(item=>Number(item.activo)).map(item=>[item.id,item.nombre]));
        app.field(detail,'priority','Prioridad','select','NORMAL',true,active(options.priorities));
        if (options.types.length) app.field(detail,'type','Tipo de incidencia','select','OTRA',true,active(options.types));
		app.check(detail,'allow_pdf','Permitir documentos PDF como evidencia');
		const followUp=app.section(target,'Responsable y validación');
		const responsible=await app.personPicker(followUp,'Responsable','crear');
		const validation=app.check(followUp,'validation','El cierre requiere validación superior');
		const approver=await app.picker(followUp,'Persona que autoriza el cierre (opcional)','operations/'+app.entity+'/approvers?action=crear');
		let event=null;if(app.entity==='incidencias' && app.can('eventos.ver') && app.moduleEnabled('eventos')) event=await app.picker(target,'Evento relacionado opcional','operations/eventos');
		const location=this.recordLocation(app,target);
        const municipality=await this.provenance(app,target);
        return form=>({...app.values(form),...location.value(),origin_municipality:municipality.values(),category_id:category.values(),person:external?.checked ? '' : person.values(),responsible:responsible.values(),approver:approver.values(),validation:validation.checked ? 1 : 0,allow_pdf:form.elements.allow_pdf.checked ? 1 : 0,event:event?.values() || ''});
	},
    async conversation(app,target) {
        const kind=app.chatCreateKind || (app.can('mensajes.enviar') ? 'direct' : 'group');
        if(kind==='direct') {
            if(!app.can('mensajes.enviar'))throw new Error('No tienes permiso para iniciar una conversación.');
            const recipient=await app.picker(target,'Destinatario','operations/contacts?permission=mensajes.enviar',false,[],true);
            target.append(app.text('p','Busca una cuenta autorizada. Al seleccionarla se abrirá su conversación existente o se iniciará una nueva.','ux-help ux-full'));
            recipient.select.addEventListener('change',()=>{if(recipient.values())queueMicrotask(()=>app.node('operation-create-form').requestSubmit());});
            return ()=>({type:'DIRECTA',recipient:recipient.values()});
        }
        const announcement=kind==='announcement';
        if(announcement && !app.can('mensajes.administrar_grupos'))throw new Error('No tienes permiso para crear anuncios.');
        const types={};if(app.can('mensajes.crear_grupos'))types.GRUPO='Seleccionar cuentas';if(app.can('mensajes.crear_grupos_estructura'))types.ESTRUCTURA='Estructura organizacional';
        if(!Object.keys(types).length)throw new Error('No tienes permiso para crear grupos.');
        const title=app.field(target,'title',announcement ? 'Título del anuncio' : 'Nombre del grupo','text','',true);
        const type=Object.keys(types).length>1 ? app.field(target,'type','Integrantes','select',Object.keys(types)[0],true,types) : {value:Object.keys(types)[0]};
        if(announcement)target.append(app.text('p','Sólo las cuentas administradoras de esta conversación pueden publicar anuncios.','ux-help ux-full'));
        const pdf=app.check(target,'allow_pdf','Permitir documentos administrativos PDF');
        const participants=app.text('div','','ux-full');target.append(participants);
        let members=null,structure=null,root=null,level=null,structureMode=null;
        const rebuild=async()=>{
            participants.replaceChildren();members=structure=root=level=structureMode=null;
            if(type.value==='GRUPO')members=await app.picker(participants,'Cuentas integrantes','operations/contacts?permission=mensajes.crear_grupos',true,[],true);
            else {
                structure=await app.picker(participants,'Estructura','structures',false,[],true);structureMode=app.field(participants,'structure_mode','Grupo basado en','select','estructura',true,{estructura:'Toda la estructura autorizada',equipo:'Equipo a cargo',nivel:'Nivel organizacional'});const subset=app.text('div','','ux-full');participants.append(subset);
                const choose=async()=>{subset.replaceChildren();root=level=null;if(structureMode.value==='equipo' && structure.values()){root=await app.picker(subset,'Responsable del equipo','structures/'+structure.values(),false,[],true);}else if(structureMode.value==='nivel'){const result=await app.api('structure-levels');level=app.field(subset,'level','Nivel','select','',true,Object.fromEntries((result.levels || result).map(item=>[item.id,item.name || item.nombre])));}};
                structure.select.addEventListener('change',app.guard(choose));structureMode.addEventListener('change',app.guard(choose));
            }
        };if(type.addEventListener)type.addEventListener('change',app.guard(rebuild));await rebuild();
        return ()=>({type:type.value,title:title.value,members:members?.values() || [],structure:structure?.values() || '',root:root?.values() || '',level:level?.value || '',structure_mode:structureMode?.value || '',announcements:announcement ? 1 : 0,allow_pdf:pdf.checked ? 1 : 0});
    }
};

const personLabels = {name: 'Nombre', last_name: 'Apellido paterno', last_name_2: 'Apellido materno', birth_date: 'Fecha de nacimiento', gender: 'Género', phone: 'Teléfono', alternate_phone: 'Teléfono alternativo', email: 'Correo', curp: 'CURP', elector_key: 'Clave de elector', ocr: 'OCR', section: 'Sección', street: 'Calle', exterior_number: 'Número exterior', interior_number: 'Número interior', postal_code: 'Código postal', references: 'Referencias', locality: 'Localidad', neighborhood: 'Colonia', latitude: 'Latitud', longitude: 'Longitud'};
let selectedPerson = null;
let detailOrganization = null;
let personEditable = false;
function personCan(action) { return window.SicratPersonCapabilities?.[action] === true; }

function identityRequest(path, method, data) {
    return $.ajax({url: `${homeURL}/api/${path}`, type: method, data: JSON.stringify(data), contentType: 'application/json', dataType: 'json'});
}
function identityError(xhr) { ShowToastMessage(xhr.responseJSON?.message || 'No se pudo completar la operación.', [403,409,422].includes(xhr.status) ? 'warning' : 'error'); }

function showPersonDuplicates(data, continueNew) {
    const box = $('#person-duplicates').empty().removeClass('hidden');
    box.append($('<p>').text(data.blocked ? 'Hay un identificador repetido. Selecciona una ficha existente.' : 'Posibles coincidencias. Revisa la ficha o confirma una persona nueva.'));
    const rows = document.createElement('div');box.append(rows);
    SicratUI.selectionTable(rows,{label:'Personas coincidentes',rows:data.matches.map(person=>({...person,value:person.id,label:`${person.code} · ${person.name}`})),choose:person=>{box.addClass('hidden');CancelPerson();openPerson(person.id);}});
    if (!data.blocked) box.append($('<button>', {type: 'button', class: 'btn bg-primary text-white'}).text('Crear persona nueva').on('click', function () { box.addClass('hidden'); continueNew(); }));
}

let personRecord = null;
let personRequestVersion = 0;
let personRequestFromOpenDialog = false;
let detailMapCleanup = null;
let detailPhoto = null;
let personEditOnly = false;
let personEditOrigin = null;
// Cada módulo monta el mismo diálogo e inicializa su base de aplicación.
function openPerson(uuid, {edit = false, origin = null, relatedVisit = false} = {}) {
    const dialog = document.getElementById('person-detail');
    document.getElementById('person-related-actions').hidden = true;
    personRequestFromOpenDialog = dialog.open;
    const version = ++personRequestVersion;
    return identityRequest(`persons/${encodeURIComponent(uuid)}`, 'get').done(function ({data:person}) {
        if (version !== personRequestVersion) return;
        const editable = person.editable && personCan('edit');
        if (edit && !editable) {
            ShowToastMessage('No tienes permiso para editar a esta persona.','warning');
            return;
        }
        if (!relatedVisit) personTrail.length=0;
        personRecord = person;
        selectedPerson = uuid;
        personEditable = editable;
        personEditOnly = edit;
        personEditOrigin = origin;
        detailOrganization = person.organization;
        $('#person-detail-title').text([person.code,[person.name,person.last_name,person.last_name_2].filter(Boolean).join(' ')].join(' · '));
        if (!edit) showPersonConsult();
        renderPersonParticipations(person);
        showPersonStructure(person);
        if (!edit) showDetailPage('record');
        const selector = $('#person-election-select').empty();
        person.participation_choices.forEach(election => selector.append($('<option>', {value:election.id,text:election.process})));
        $('#person-participation-options').prop('open',false).prop('hidden',!personCan('participate') || !person.participation_choices.length);
        selector.closest('label').prop('hidden',!personCan('participate') || !person.participation_choices.length);
        $('#person-participate').prop('hidden',!personCan('participate') || !person.participation_choices.length);
        if (!dialog.open) {
            dialog.showModal();
            dialog.scrollTop = 0;
        }
        if (edit) {
            editPerson();
            document.querySelector('#person-edit-fields [name=name]')?.focus({preventScroll:true});
        }
        window.SicratPersonActions.show(uuid);
        if (!edit && typeof window.InitializePersonOperations==='function') window.InitializePersonOperations(uuid,homeURL);
    }).fail(identityError);
}

function personMode(editing) {
    detailMapCleanup?.(); detailMapCleanup = null;
    detailPhoto?.destroy(); detailPhoto = null;
    $('#person-edit-form').prop('hidden',!editing);
    $('#person-consult, #person-context, #person-detail-tabs').prop('hidden',editing);
    $('#person-gallery, #person-coordination').empty().prop('hidden',true);
    $('#person-edit').prop('hidden',editing || !personEditable);
    $('#person-edit-fields, #person-consult').empty();
}

function refreshPersonPortrait() {
    const person = personRecord;
    detailPhoto?.destroy();
    if (window.SicratPersonPhoto) {
        const photo = $('#person-portrait').empty();
        detailPhoto = window.SicratPersonPhoto.mount(photo[0],{photo:person.photo,editable:false});
        const portrait=photo[0].querySelector('img');
        if (person.photo && portrait) {
            const trigger=document.createElement('button');
            trigger.type='button';
            trigger.className='gallery-portrait';
            trigger.title='Ampliar fotografía';
            portrait.replaceWith(trigger);
            trigger.append(portrait);
            trigger.onclick=()=>showDetailPage('photos',true);
        }
    }
}

function showPersonConsult() {
    personMode(false);
    const person = personRecord, box = $('#person-consult');
    const photo = $('<div>',{class:'ux-full',id:'person-portrait'});
    box.append(photo);
    refreshPersonPortrait();
    const values = {...person,section:person.section_name,gender:person.gender_name,
        neighborhood:person.location?.neighborhood, locality:person.location?.localidad,
        municipality:person.location?.municipio,state:person.location?.estado};
    const labels = {...personLabels,locality:'Localidad',municipality:'Municipio',state:'Estado'};
    const sections = [
        ['Datos personales',['name','last_name','last_name_2','birth_date','gender','curp','elector_key','ocr']],
        ['Contacto',['phone','alternate_phone','email']],
        ['Datos electorales',['section']],
        ['Domicilio',['street','exterior_number','interior_number','neighborhood','locality','municipality','state','postal_code','references']]
    ];
    sections.forEach(([title,keys])=>{
        const section = $('<section>').append($('<h6>').text(title));
        const list = $('<dl>');
        const filled = keys.filter(key => values[key]!=null && values[key]!=='');
        filled.forEach(key => {
            list.append($('<div>').append($('<dt>').text(labels[key]),$('<dd>').text(values[key])));
        });
        section.append(filled.length ? list : $('<p>',{class:'ux-help'}).text('Sin dato'));
        box.append(section);
    });
    const point = SicratPersonMap.coordinates(person.latitude,person.longitude);
    if (point) {
        const section = $('<section>',{class:'ux-full'}).append($('<h6>').text('Ubicación'));
        box.append(section);
        if (person.coordinates_need_review) section.append($('<p>',{class:'ux-help'}).text('El domicilio cambió. La ubicación guardada requiere revisión.'));
        if (person.coordinates_origin) section.append($('<p>',{class:'ux-help'}).text(({gps:'Captura GPS',manual:'Selección manual',importacion:'Importación',historica:'Ubicación histórica'})[person.coordinates_origin] || 'Ubicación registrada'));
        detailMapCleanup = SicratPersonMap.mount(section[0],{point,id:'person-location-map'});
    }
}

let personSectionsRequest, personGendersRequest;
function personSections() {
    return personSectionsRequest ??= SicratPhase3.pages('sections','sections').catch(error => {
        personSectionsRequest = null;
        throw error;
    });
}
function editPerson() {
    if (!personEditable || !personRecord) return;
    const person = personRecord;
    personMode(true);
    const fields = $('#person-edit-fields').empty();
    const photo = $('<div>',{class:'ux-section'}).appendTo(fields);
    detailPhoto = window.SicratPersonPhoto?.mount(photo[0],{photo:person.photo,person:person.id});
    const groups = {};
    const categories = {personal:'Datos personales',contact:'Contacto',address:'Domicilio'};
    Object.entries(categories).forEach(function ([key, title]) {
        const section = $('<fieldset>', {class:'ux-section'}); section.append($('<legend>').text(title));
        groups[key] = $('<div>', {class:'ux-form-grid'}); section.append(groups[key]); fields.append(section);
    });
    Object.entries(personLabels).forEach(function ([key, label]) {
        if (key === 'locality') return;
        const group = ['phone','alternate_phone','email'].includes(key) ? groups.contact : ['section','street','exterior_number','interior_number','postal_code','references','neighborhood','latitude','longitude'].includes(key) ? groups.address : groups.personal;
        const control = key === 'references' ? $('<textarea>', {rows:3}) : ['section', 'neighborhood', 'gender'].includes(key) ? $('<select>') : $('<input>', {type: key === 'birth_date' ? 'date' : key === 'email' ? 'email' : ['phone','alternate_phone'].includes(key) ? 'tel' : 'text'});
        control.attr({name: key, class: 'form-input'}).val(person[key] ?? '').prop('disabled',!personEditable);
        if (['latitude','longitude'].includes(key)) control.attr({type:'number',step:'any',min:key==='latitude'?-90:-180,max:key==='latitude'?90:180}).prop('required',false);
        if (key === 'name') control.prop('required', true);
        if (key === 'section' || key === 'gender') {
            control.prop('disabled',true);
            const section = key === 'section';
            const empty = section ? 'Sin sección' : 'Sin género';
            const currentLabel = section ? person.section_name || 'Sección registrada' : person.gender_name || person.gender;
            const load = section ? personSections() : (personGendersRequest ??= SicratPhase3.pages('genders','genders').catch(error => {
                personGendersRequest = null;
                throw error;
            }));
            const fill = options => {
                control.empty().append($('<option>',{value:'',text:empty}));
                options.forEach(option=>control.append($('<option>',{value:option.id,text:section ? option.section : option.genero})));
                if (person[key] && !options.some(option=>option.id===person[key])) {
                    control.append($('<option>',{value:person[key],text:currentLabel}));
                }
                control.val(person[key] || '');
            };
            fill([]);
            load.then(options => {
                if (control[0].isConnected) {
                    fill(options);
                    control.prop('disabled',false);
                }
            }).catch(error => {
                if (control[0].isConnected) SicratFeedback.error(error);
            });
        }
        if (key === 'neighborhood') {
            mountPersonTerritory(group[0],person);
            return;
        }
        group.append($('<label>').text(label).append(control));
    });
    const source = $('<input>',{type:'hidden',name:'coordinate_source'}).appendTo(groups.address)[0];
    detailMapCleanup = SicratPersonMap.mount(groups.address[0],{organization:person.organization,id:'person-location-map',
        fields:['latitude','longitude'].map(key=>document.querySelector('#person-edit-fields [name='+key+']')),onSource:value=>source.value=value});
}

function renderPersonParticipations(person) {
    const current=document.getElementById('electoral-context-select')?.value;
    const otherParticipations=person.participations.filter(item=>!person.structure?.available || item.id!==current);
        const participations = $('#person-participations').empty();
        const table = $('<table>'); table.append($('<thead>').append($('<tr>').append($('<th>').text('Elección'),$('<th>').text('Estado'),$('<th>').text('Acción'))));
        const rows = $('<tbody>'); table.append(rows); if (otherParticipations.length) participations.append(table);

        otherParticipations.forEach(function (participation) {
            const line = $('<tr>').append($('<td>').text(participation.process),$('<td>').append($('<span>', {class:'ux-badge ' + (participation.active ? 'ux-badge-success' : 'ux-badge-neutral')}).text(participation.active ? 'Activa' : 'Retirada')));
            const button = $('<button>', {type: 'button', class: 'btn text-primary'}).text(participation.active ? 'Retirar' : 'Reactivar');
            button.on('click', async function () {
                if (!personCan('participate') || !participation.can_participate) return;
                if (participation.active && !await window.SicratFeedback.confirm('¿Retirar la participación de esta elección?',{confirm:'Retirar participación'})) return;
                window.SicratFeedback.execute(this,()=>identityRequest(`persons/${person.id}/participations`, 'post', {processes:[participation.id],active:participation.active ? 0 : 1}).done(()=>openPerson(person.id))).catch(identityError);
            });
            line.append($('<td>').append(participation.can_participate && personCan('participate') ? button : document.createTextNode('Sólo consulta'))); rows.append(line);
        });
}

async function refreshPersonStructure(uuid) {
    const version=personRequestVersion;
    const {data}=await identityRequest(`persons/${uuid}`,'get');
    if (version!==personRequestVersion || selectedPerson!==uuid) return;
    personRecord=data;
    showPersonStructure(data);
    renderPersonParticipations(data);
}

function showPersonStructure(person) {
    const box=$('#person-structure').empty(),actions=$('#person-structure-action').empty(),context=person.structure;
    const card=$('<div>',{class:'person-structure-card'});box.append(card);
    if(!context?.available){card.append($('<p>',{class:'ux-help'}).text(context?.message || 'Selecciona una elección.'));return;}
    card.append($('<h6>').text(context.election));
    const badges=$('<div>',{class:'ux-actions my-3'}).append(SicratUI.badge(context.participates?'Participación electoral activa':'Sin participación electoral activa',context.participates));card.append(badges);
    const current=document.getElementById('electoral-context-select')?.value;
    const participation=person.participations.find(item=>item.id===current);
    if(participation?.can_participate && personCan('participate')){
        const action=$('<button>',{type:'button',class:'btn'}).text(participation.active?'Retirar participación':'Reactivar participación');
        action.on('click',async function(){if(participation.active&&!await SicratFeedback.confirm('¿Retirar la participación de esta elección?',{confirm:'Retirar participación'}))return;SicratFeedback.execute(this,async()=>{await identityRequest(`persons/${person.id}/participations`,'post',{processes:[current],active:participation.active?0:1});await refreshPersonStructure(person.id);}).catch(identityError);});badges.append(action);
    }
    const active=context.members.filter(member=>member.active);
    if(!active.length)card.append($('<strong>').text('Sin estructura asignada'),$('<p>',{class:'ux-help'}).text('Esta persona todavía no pertenece a un equipo dentro de esta elección.'));
    context.members.forEach(member=>{
        const section=$('<div>',{class:'person-structure-member'});section.append(SicratUI.badge(member.active?'Integrante activo':'Integrante inactivo',member.active));
        const list=$('<dl>',{class:'person-structure-data'});[['Nivel',member.level_name || 'Sin nivel'],['Responsable',member.responsible || 'Sin responsable directo'],['Estructura',member.name]].forEach(([label,value])=>list.append($('<div>').append($('<dt>').text(label),$('<dd>').text(value))));
        const open=$('<a>',{class:'btn',href:`${homeURL}/structure/?structure=${encodeURIComponent(member.structure)}&member=${encodeURIComponent(member.id)}`}).append(SicratUI.icon('network'),document.createTextNode(member.active ? 'Ver en estructura' : 'Abrir estructura'));section.append(list);card.append(section);
        if(member.active) actions.append(open); else section.append(open);
    });
    if(!active.length&&context.can_form&&context.assignment_structures?.length){const assign=$('<button>',{id:'person-assign-structure',type:'button',class:'btn bg-primary text-white mt-3'}).append(SicratUI.icon('users'),document.createTextNode(context.own_structure ? 'Agregar a mi estructura' : 'Asignar a estructura'));assign.on('click',()=>SicratFeedback.execute(assign[0],()=>AssignPersonStructure(person)).catch(identityError));actions.append(assign);}
}

function mountPersonTerritory(parent, person = {}) {
    const target = $('<input>',{type:'hidden',name:'neighborhood',value:person.neighborhood || ''});
    const locality = $('<input>',{type:'hidden',name:'locality',value:person.locality || ''});
    const summary = $('<span>',{class:'block'}).text(person.location
        ? [person.location.neighborhood,person.location.localidad,person.location.municipio,person.location.estado].filter(Boolean).join(' · ')
        : 'Sin localidad');
    const choose = $('<button>',{type:'button',class:'btn btn-sm text-primary'}).append(SicratUI.icon('map-pin'),document.createTextNode('Seleccionar localidad'));
    choose.on('click',()=>choosePersonNeighborhood(target,summary,person.location,locality,$(parent).closest('form').find('[name=postal_code]')));
    const field = $('<div>').append($('<span>',{class:'block'}).text('Localidad y colonia'),target,locality,summary,choose);
    parent.append(field[0]);
    return field[0];
}

function choosePersonNeighborhood(target, summary, current, localityTarget, postal) {
    const dialog = $('<dialog>', {id:'person-neighborhood-dialog',class:'card p-5 w-full max-w-xl', 'aria-label':'Seleccionar localidad y colonia'});
    const form = $('<form>', {class:'ux-form-grid'});
    dialog.append($('<h6>', {class:'card-title mb-4'}).text('Seleccionar localidad y colonia'),form);
    const fields = ['Estado','Municipio','Localidad','Colonia'].map(label => {
        const select = $('<select>', {class:'form-input', 'aria-label':label,required:label!=='Colonia',disabled:true});
        form.append($('<label>').text(label).append(select)); return select;
    });
    const [state, municipality, locality, neighborhood] = fields;
    const confirm = $('<button>', {type:'submit',class:'btn bg-primary text-white',disabled:true}).text('Usar esta ubicación');
    const cancel = $('<button>', {type:'button',class:'btn'}).text('Cancelar').on('click',()=>dialog[0].close());
    const status = $('<p>', {class:'ux-full ux-help',role:'status'});
    const clear = $('<button>',{type:'button',class:'btn'}).text('Quitar selección').on('click',()=>{
        target.val('').removeData('location'); localityTarget.val(''); summary.text('Sin localidad'); dialog[0].close();
    });
    const postalChoices = $('<select>',{class:'form-input','aria-label':'Códigos postales del catálogo'});
    const usePostal = $('<button>',{type:'button',class:'btn btn-sm'}).text('Usar código postal').on('click',()=>{
        if (postal.length && !postal.val() && postalChoices.val()) postal.val(postalChoices.val());
        updateChoice();
    });
    const postalOptions = $('<div>',{class:'ux-actions ux-full',hidden:true}).append(postalChoices,usePostal);
    form.append(status,postalOptions,$('<div>', {class:'ux-actions ux-modal-footer ux-full'}).append(clear,cancel,confirm));
    $('body').append(dialog);
    dialog[0].showModal();
    const requests = new Map(); let changed = false;
    function updateChoice() {
        confirm.prop('disabled',!locality.val());
        postalOptions.prop('hidden',!postal.length || !!postal.val() || postalChoices[0].options.length<2);
        usePostal.prop('disabled',!postalChoices.val());
    }
    function clearFrom(index) {
        postalChoices.empty().append($('<option>',{value:'',text:'Código postal del catálogo'}));
        for (let i=index;i<fields.length;i++) {
            requests.get(i)?.abort(); requests.delete(i);
            fields[i].empty().append($('<option>', {value:'',text:i===3?'Sin colonia':'Selecciona'})).prop('disabled',true);
        }
        updateChoice();
    }
    function options(index,path,key,label,selected) {
        clearFrom(index); status.text('Cargando opciones…');
        const request = $.getJSON(`${homeURL}/api/${path}`); requests.set(index,request);
        return request.then(response => {
            if (!dialog[0].open || requests.get(index)!==request) return false;
            const rows = response.data[key];
            rows.forEach(item => fields[index].append($('<option>', {value:item.id,text:item[label] + (index===3 && item.codigo_postal ? ` · CP ${item.codigo_postal}` : ''),'data-postal':index===3 ? item.codigo_postal : null})));
            fields[index].prop('disabled',!rows.length);
            if (selected) fields[index].val(String(selected));
            if (index===3) {
                for (const code of response.data.postal_codes || []) postalChoices.append($('<option>',{value:code,text:code}));
            }
            status.text(rows.length ? '' : (index===3 ? 'Puedes usar la localidad sin seleccionar una colonia.' : 'No hay opciones registradas para esta selección.'));
            updateChoice(); return true;
        },xhr => { if (xhr.statusText!=='abort' && dialog[0].open) { status.text('No fue posible cargar las opciones. Vuelve a seleccionar o abre el selector de nuevo.'); identityError(xhr); } return false; });
    }
    state.on('change',()=>{changed=true;clearFrom(1);if(state.val())options(1,`states/${state.val()}/municipalities`,'municipalities','municipio');});
    municipality.on('change',()=>{changed=true;clearFrom(2);if(municipality.val())options(2,`municipalities/${municipality.val()}/localities`,'localities','localidad');});
    locality.on('change',()=>{changed=true;clearFrom(3);if(locality.val())options(3,`localities/${locality.val()}/neighborhoods`,'neighborhoods','colonia');});
    neighborhood.on('change',()=>{
        const suggestion = neighborhood.find(':selected').attr('data-postal');
        if (suggestion) postalChoices.val(suggestion);
        updateChoice();
    });
    postalChoices.on('change',updateChoice);
    form.on('submit',event=>{
        event.preventDefault(); if (!locality.val() || confirm.prop('disabled')) return;
        target.val(neighborhood.val() || '');
        localityTarget.val(locality.val());
        summary.text([neighborhood.val() && neighborhood.find(':selected').text(),locality.find(':selected').text(),municipality.find(':selected').text(),state.find(':selected').text()].filter(Boolean).join(' · '));
        current = {state:state.val(),municipality:municipality.val(),locality:locality.val()};
        target.data('location',current); dialog[0].close();
    });
    dialog.on('close',()=>{requests.forEach(request=>request.abort());dialog.remove();});
    (async()=>{
        const location = target.data('location') || current;
        await options(0,'states','states','estado',location?.state);
        if (changed || !dialog[0].open || !state.val()) return;
        await options(1,`states/${state.val()}/municipalities`,'municipalities','municipio',location?.municipality);
        if (changed || !dialog[0].open || !municipality.val()) return;
        await options(2,`municipalities/${municipality.val()}/localities`,'localities','localidad',location?.locality);
        if (changed || !dialog[0].open || !locality.val()) return;
        await options(3,`localities/${locality.val()}/neighborhoods`,'neighborhoods','colonia',target.val());
    })();
}

const personTrail=[];
function showDetailPage(page,preview=false) {
    const dialog=document.getElementById('person-detail');
    const fields=dialog.querySelector('#person-detail-tabs');
    for (const tab of fields.querySelectorAll('[data-detail-page]')) tab.setAttribute('aria-pressed',String(tab.dataset.detailPage===page));
    $('#person-consult,#person-context').prop('hidden',page!=='record');
    const gallery=document.getElementById('person-gallery'), tree=document.getElementById('person-coordination');
    gallery.hidden=page!=='photos';
    tree.hidden=page!=='structure';
    $('#person-edit').prop('hidden',page!=='record' || !personEditable);
    if (page==='photos') SicratGallery.mount(gallery,personRecord,personEditable,preview);
    if (page==='structure' && !tree.childElementCount) {
        SicratCoordination.context(tree,personRecord,async id=>{
            const saved={id:selectedPerson,scroll:dialog.scrollTop,tree:document.createDocumentFragment()};
            personTrail.push(saved);
            for (const child of Array.from(tree.childNodes)) saved.tree.append(child);
            try { await openPerson(id,{relatedVisit:true}); dialog.scrollTop=0; }
            catch {personTrail.pop();tree.append(saved.tree);}
        });
    }
    document.getElementById('person-previous').hidden=!personTrail.length;
}
function InitializePersonIdentity(onSaved = () => {}) {
    SicratPhase3.base = homeURL;
    const dialog = document.getElementById('person-detail');
    const previous = document.createElement('button');
    Object.assign(previous,{id:'person-previous',className:'btn',textContent:'← Ficha anterior',type:'button',hidden:true});
    document.getElementById('person-detail-actions').prepend(previous);
    previous.onclick=async ()=>{
        const saved=personTrail.pop();
        if (!saved) return;
        await openPerson(saved.id,{relatedVisit:true});
        const tree=document.getElementById('person-coordination');
        tree.replaceChildren(saved.tree);
        showDetailPage('structure');
        dialog.scrollTop=saved.scroll;
    };
    for(const tab of dialog.querySelectorAll('[data-detail-page]')) tab.onclick=()=>showDetailPage(tab.dataset.detailPage);
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        if (personRequestFromOpenDialog) personRequestVersion++;
        detailMapCleanup?.();
        detailMapCleanup = null;
        detailPhoto?.destroy(); detailPhoto = null;
        personTrail.length=0;
        $('#person-coordination, #person-gallery').empty();
        selectedPerson = personRecord = null;
        personEditable = personEditOnly = false;
        if (personEditOrigin?.isConnected) personEditOrigin.focus({preventScroll:true});
        personEditOrigin = null;
    });
    $('#person-edit').on('click',function () { SicratPhase3.run(editPerson,this); });
    $('#person-edit-cancel').on('click',() => {
        if (personEditOnly) dialog.close();
        else showPersonConsult();
    });
    $(document).on('click', '.person-open', function (event) { if (event.target.matches('.merge-check')) return; openPerson($(this).attr('data-id')); });
    $(document).on('keydown', 'tr.person-open', function(event) { if (event.target===this && ['Enter',' '].includes(event.key)) { event.preventDefault(); openPerson($(this).attr('data-id')); } });
    $('#person-edit-form').on('submit', function (event) {
        event.preventDefault();
        if (!dialog.open || this.hidden || !personCan('edit') || !personEditable) return;
        const form = this, uuid = selectedPerson, editOnly = personEditOnly, version = personRequestVersion;
        const data = Object.fromEntries(new FormData(form));
        const nameFields = ['name','last_name','last_name_2'];
        const names = nameFields.map(key=>String(data[key] ?? personRecord[key] ?? '').trim());
        const savedName = {
            name:names.filter(Boolean).join(' '),
            initials:names.slice(0,2).map(name=>Array.from(name)[0] || '').join('').toLocaleUpperCase('es'),
            name_changed:nameFields.some((key,index)=>String(personRecord[key] ?? '')!==names[index]),
        };
        window.SicratFeedback.execute(form, async () => {
            const cancel = document.getElementById('person-edit-cancel');
            cancel.disabled = true;
            try {
                const response = await identityRequest(`persons/${uuid}`, 'put', data);
                onSaved(uuid,savedName);
                if (dialog.open && version===personRequestVersion) {
                    if (editOnly) dialog.close();
                    else await openPerson(uuid);
                }
                ShowToastMessage(response.data.identity_warnings?.length ? 'Información guardada. Hay coincidencias de identidad en otras fichas.' : 'Información guardada.', 'success');
            } finally { cancel.disabled = false; }
        }).catch(identityError);
    });
    $('#person-participate').on('click', function () {
        if (!personCan('participate')) return;
        window.SicratFeedback.execute(this,()=>identityRequest(`persons/${selectedPerson}/participations`, 'post', {processes: $('#person-election-select').val() || [], active: 1}).done(function () { openPerson(selectedPerson); })).catch(identityError);
    });
    $('#identity-policy-open').on('click', function () {
        identityRequest(`organizations/${$('#select-persons-organization').val()}/identity-policy`, 'get').done(function (response) {
            $('#identity-curp').prop('checked', Number(response.data.curp_unica) === 1);
            $('#identity-key').prop('checked', Number(response.data.clave_elector_unica) === 1);
            document.getElementById('identity-policy').showModal();
        }).fail(identityError);
    });
    $('#identity-policy-form').on('submit', function (event) {
        event.preventDefault();
        identityRequest(`organizations/${$('#select-persons-organization').val()}/identity-policy`, 'put', {curp_unique: $('#identity-curp').is(':checked') ? 1 : 0, elector_key_unique: $('#identity-key').is(':checked') ? 1 : 0}).done(function () { document.getElementById('identity-policy').close(); ShowToastMessage('Reglas guardadas.', 'success'); }).fail(identityError);
    });
}

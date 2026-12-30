'use strict';

window.SicratMapping = function (form, data, fields) {
    const normalize = text => String(text).normalize('NFD').replace(/\p{Diacritic}/gu,'').toLowerCase()
        .replace(/[^a-z0-9]+/g,' ').trim();
    const defaults={"name": "Nombre(s)", "last_name": "Apellido paterno", "last_name_2": "Apellido materno", "code": "Código de Persona", "curp": "CURP", "elector_key": "Clave de elector", "birth_date": "Fecha de nacimiento", "gender": "Género", "phone": "Teléfono 1", "alternate_phone": "Teléfono 2", "email": "Correo electrónico", "street": "Calle", "exterior_number": "Número exterior", "interior_number": "Número interior", "neighborhood": "Colonia", "postal_code": "Código postal", "locality": "Localidad", "municipality": "Municipio", "state": "Estado", "references": "Referencias", "section": "Sección", "federal_district": "Distrito federal", "local_district": "Distrito local"};
    const aliases = {
        name:['nombre','nombre s','nombres'],last_name:['apellido','apellido paterno','paterno','primer apellido'],
        last_name_2:['materno','segundo apellido','apellido materno'],code:['codigo','codigo de persona','codigo persona','codigo interno de persona'],
        phone:['telefono','tel','telefono 1','celular','telefono principal'],alternate_phone:['telefono 2','telefono secundario','celular 2'],
        email:['correo','correo electronico','email'],gender:['sexo','genero'],section:['seccion','seccion electoral'],
        exterior_number:['numero exterior','num exterior','no ext','numero ext'],interior_number:['numero interior','num interior','no int'],
        postal_code:['codigo postal','cp','c p'],references:['referencias','referencias domicilio','referencias del domicilio'],birth_date:['fecha de nacimiento','fecha nacimiento'],
        elector_key:['clave de elector','clave elector'],local_district:['distrito local','distrito electoral local'],
        federal_district:['distrito federal','distrito electoral federal']
    };
    const block=document.createElement('div');
    block.className='ux-full my-3';
    const picker=document.createElement('select'), name=document.createElement('input'), note=document.createElement('p');
    picker.className=name.className='form-input';
    picker.setAttribute('aria-label','Usar plantilla');
    picker.add(new Option('Detección de encabezados',''));
    for (const [index,item] of (data.templates || []).entries()) picker.add(new Option(item.name,String(index)));
    name.maxLength=90;
    name.placeholder='Guardar como plantilla personal (opcional)';
    name.setAttribute('aria-label',name.placeholder);
    note.className='ux-help';
    block.append(picker,name,note);
    form.prepend(block);
    function apply() {
        const profile=picker.value==='' ? null : data.templates[Number(picker.value)].headers;
        const missing=[],used=new Set();
        for (const [key,control] of fields) {
            const wanted=profile?.[key];
            const labels=[...(aliases[key] || []),normalize(key),normalize(defaults[key] || control.closest('label')?.firstChild?.textContent)];
            const index=data.headers.findIndex(header=>normalize(header) && (wanted ? normalize(header)===normalize(wanted) : labels.includes(normalize(header))));
            if (wanted && index<0) missing.push(wanted);
            control.value=index<0 || used.has(index) || (profile && !wanted) ? '' : String(index);
            if (control.value) used.add(index);
        }
        note.textContent=missing.length ? 'Faltan columnas de la plantilla · '+missing.join(', ') :
            'Revisa las columnas. Elige el tipo de distrito sólo cuando lo indique el archivo.';
    }
    for (const [,control] of fields) {
        control.addEventListener('change',()=>{
            if (!control.value) return;
            for (const [key,other] of fields) {
                if (control!==other && control.value===other.value) {
                    other.value='';
                    note.textContent='Se retiró la asignación anterior de '+(defaults[key] || key)+'. Revisa la vista previa.';
                }
            }
        });
    }
    picker.addEventListener('change',apply);
    apply();
    name.geography=window.SicratGeography.mapping(block,picker,data.templates || []);
    return name;
};

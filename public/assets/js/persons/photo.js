'use strict';
(() => {
    const element = (tag, attributes = {}) => Object.assign(document.createElement(tag), attributes);
    function action(label, icon, style = '') {
        const button = element('button', {type:'button',className:'btn btn-sm '+style});
        SicratUI.labeledAction(button,label,icon);
        return button;
    }
    function mount(parent, {photo, editable = true, person} = {}) {
        const frame = element('div',{className:'person-photo'});
        const avatar = element('span',{className:'person-photo-avatar',title:'Sin fotografía'});
        avatar.append(SicratUI.icon('user-round'));
        avatar.setAttribute('aria-label','Sin fotografía');
        const image = element('img',{alt:'Fotografía de la persona',hidden:true});
        frame.append(avatar,image);
        parent.append(frame);
        let localUrl, file;
        function preview(url) {
            avatar.hidden = Boolean(url);
            image.hidden = !url;
            if (url) image.src = url;
            else image.removeAttribute('src');
        }
        image.addEventListener('error',() => {
            preview(null);
            if (file) status.textContent = 'El navegador no puede mostrar este formato. Se aplicará el recorte centrado.';
        });
        const savedUrl = () => photo ? `${homeURL}/media/${encodeURIComponent(photo)}?size=thumb` : null;
        const status = element('p',{className:'ux-help'});
        status.setAttribute('role','status');
        preview(savedUrl());
        if (!editable) return {destroy:() => frame.remove()};

        const side = element('div',{className:'min-w-0'});
        const actions = element('div',{className:'ux-actions'});
        const accept = 'image/jpeg,image/png,image/webp';
        let limits;
        window.SicratPhase3?.request('photo-settings').then(({data})=>{
            limits=data;
            picker.accept=data.formats.map(f=>'image/'+f).join(',');
        }).catch(()=>{});
        const picker = element('input',{type:'file',accept,hidden:true});
        const camera = element('input',{type:'file',accept:'image/*',hidden:true});
        camera.setAttribute('capture','environment');
        const choose = action(photo ? 'Sustituir foto' : 'Elegir foto','image');
        const capture = action('Cámara','camera');
        const clear = action('Descartar selección','x');
        const remove = action('Retirar foto','trash-2','text-danger');
        const save = action('Guardar foto','check','bg-primary text-white');
        actions.append(choose);
        if (navigator.mediaDevices?.getUserMedia && 'capture' in camera) actions.append(capture);
        actions.append(clear,remove,save);
        const crop = element('details',{className:'my-2',hidden:true});
        SicratUI.accordion(crop,'Ajustar recorte','crop');
        const controls = [['x','Posición horizontal','0','1','0.5'],['y','Posición vertical','0','1','0.5'],['zoom','Acercamiento','1','3','1']]
            .map(([key,label,min,max,value]) => {
                const wrapper = element('label',{className:'block',textContent:label});
                const input = element('input',{type:'range',min,max,value,step:'0.01',className:'w-full'});
                wrapper.append(input); crop.append(wrapper);
                input.addEventListener('input',draw);
                return {key,input,value};
            });
        const canvas = element('canvas',{width:96,height:128,hidden:true});
        canvas.setAttribute('aria-label','Vista previa del recorte');
        frame.append(canvas);
        side.append(actions,picker,camera,crop,status);
        frame.append(side);

        function draw() {
            if (!file || !image.naturalWidth || !image.naturalHeight) return;
            const [x,y,zoom] = controls.map(({input})=>Number(input.value));
            const {naturalWidth:w,naturalHeight:h} = image;
            const height = Math.min(w*4/3,h)/zoom, width = height*3/4;
            const context = canvas.getContext('2d');
            context.clearRect(0,0,96,128);
            context.drawImage(image,(w-width)*x,(h-height)*y,width,height,0,0,96,128);
            canvas.hidden = false;
            image.hidden = true;
            crop.hidden = false;
        }
        image.addEventListener('load',draw);
        function reset() {
            if (localUrl) URL.revokeObjectURL(localUrl);
            localUrl = file = null;
            crop.hidden = canvas.hidden = clear.hidden = save.hidden = true;
            crop.open = false;
            remove.hidden = !photo;
            controls.forEach(({input,value})=>input.value=value);
            status.textContent = '';
            preview(savedUrl());
        }
        async function select(event) {
            const selected = event.target.files[0];
            event.target.value = '';
            if (!selected) return;
            reset();
            try { file = limits && window.SicratGallery ? await SicratGallery.prepare(selected,limits) : selected; }
            catch (error) { status.textContent=error.message; return; }
            localUrl = URL.createObjectURL(file);
            preview(localUrl);
            clear.hidden = false;
            save.hidden = !person;
            remove.hidden = true;
        }
        function append(data) {
            if (!file) return false;
            data.append('photo',file);
            for (const {key,input} of controls) data.append('crop_'+key,input.value);
            return true;
        }
        picker.addEventListener('change',select);
        camera.addEventListener('change',select);
        choose.onclick = () => picker.click();
        capture.onclick = () => camera.click();
        clear.onclick = reset;
        const endpoint = `${homeURL}/api/persons/${encodeURIComponent(person || '')}/photo`;
        async function change(button, settings) {
            status.textContent = 'Procesando fotografía…';
            frame.setAttribute('aria-busy','true');
            try {
                await SicratFeedback.execute(button,async () => {
                    const response = await $.ajax({url:endpoint,dataType:'json',...settings});
                    if (!frame.isConnected || selectedPerson!==person) return;
                    photo = response.data.photo;
                    personRecord.photo = photo;
                    SicratUI.labeledAction(choose,photo ? 'Sustituir foto' : 'Elegir foto','image');
                    reset();
                    ShowToastMessage(response.message,'success');
                });
            } catch (error) { identityError(error); }
            finally { frame.removeAttribute('aria-busy'); status.textContent = ''; }
        }
        save.onclick = () => {
            const data = new FormData();
            if (append(data)) change(save,{type:'post',data,processData:false,contentType:false});
        };
        remove.onclick = async () => {
            if (await SicratFeedback.confirm('¿Retirar la fotografía de esta persona?',{confirm:'Retirar foto'})) change(remove,{type:'delete'});
        };
        reset();
        return {append,destroy:() => { reset(); frame.remove(); }};
    }
    window.SicratPersonPhoto = {mount};
})();

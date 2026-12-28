'use strict';

(() => {
    const node = (tag,text,cls='') => Object.assign(document.createElement(tag),{textContent:text ?? '',className:cls});
    const button = (label,run,cls='') => {
        const el = node('button',label,'btn btn-sm '+cls);
        el.type = 'button';
        el.onclick = run;
        return el;
    };
    const media = (id,thumb=false) => homeURL+'/media/'+encodeURIComponent(id)+(thumb ? '?size=thumb' : '');

    // Sólo se reduce una entrada que excede la resolución de destino. El servidor valida cada parte.
    async function prepare(file,limits) {
        if (!file.size || file.size>limits.bytes) throw new Error('La fotografía supera el tamaño de entrada permitido.');
        if (!window.createImageBitmap || !['image/jpeg','image/webp','image/png'].includes(file.type)) return file;
        let bitmap;
        try {
            bitmap = await createImageBitmap(file,{imageOrientation:'from-image'});
            const {width,height} = bitmap;
            const scale = limits.edge/Math.max(width,height);
            if (width*height>limits.pixels || Math.max(width,height)>limits.maxEdge || scale>=1) return file;
            const canvas = node('canvas');
            canvas.width = Math.max(1,Math.round(width*scale));
            canvas.height = Math.max(1,Math.round(height*scale));
            const context = canvas.getContext('2d');
            context.imageSmoothingQuality = 'high';
            context.drawImage(bitmap,0,0,canvas.width,canvas.height);
            const blob = await new Promise(resolve=>canvas.toBlob(resolve,'image/webp',limits.quality/100));
            if (blob?.type==='image/webp' && blob.size<file.size) return new File([blob],'foto.webp',{type:blob.type});
        } catch { /* El servidor conserva el decodificador de respaldo. */ }
        finally { bitmap?.close(); }
        return file;
    }

    async function mount(panel,person,editable,preview=false) {
        const path = 'persons/'+person.id;
        const ui = window.SicratPhase3;
        const gallery = node('div',null,'photo-gallery');
        const reader = node('div',null,'gallery-reader');
        const actions = node('div',null,'ux-actions');
        const status = node('p','Consultando fotografías…','ux-help');
        status.setAttribute('role','status');
        const progress = node('progress');
        progress.max = 100;
        progress.hidden = true;
        const message = node('p',null,'ux-help');
        const frame = node('div');
        frame.append(actions,message,status,progress,reader,gallery);
        panel.replaceChildren(frame);
        let limits, busy=false;
        const update = async () => {
            const {data} = await ui.request(path+'/photos');
            if (!frame.isConnected) return;
            limits = data.limits;
            const profile = data.items.find(item=>item.profile);
            if (person === personRecord) {
                person.photo = profile?.id ?? null;
                refreshPersonPortrait();
            }
            const count = data.items.length;
            status.textContent = count ? count+' de '+limits.count+' fotografías' : 'Sin fotografías registradas';
            gallery.replaceChildren();
            actions.replaceChildren();
            frame.querySelectorAll('input[type=file]').forEach(input=>input.remove());
            reader.replaceChildren();
            actions.hidden=message.hidden=gallery.hidden=false;
            if (editable) {
                message.textContent = 'Hasta '+limits.megabytes+' MB por archivo · '+limits.formats.join(', ').toUpperCase();
                const add = fileButton('Agregar fotos',null,false,true);
                add.disabled = count>=limits.count;
                actions.append(add);
                if ('capture' in document.createElement('input')) {
                    const camera = fileButton('Cámara',null,true);
                    camera.disabled = add.disabled;
                    actions.append(camera);
                }
            }
            if (preview && profile) {view(profile);preview=false;}
            data.items.forEach(item=>{
                const card = node('article',null,'person-gallery-card');
                const image = Object.assign(node('img'),{src:media(item.id,true)+'&v='+item.revision,alt:'Ampliar fotografía',loading:'lazy'});
                const open = button('',()=>view(item),'gallery-preview');
                open.append(image);
                card.append(open,node('strong',item.profile ? 'Foto de perfil' : 'Fotografía'),
                    node('small',item.date+' · '+item.by,'ux-help'));
                const tools = node('div',null,'ux-actions');
                const download = node('a','Descargar','btn btn-sm');
                download.href = media(item.id);
                download.download = 'fotografia.webp';
                tools.append(download);
                if (editable) {
                    if (!item.profile) tools.append(button('Usar de perfil',()=>change('profile',item)));
                    tools.append(button('Encuadrar',()=>view(item,true)),fileButton('Reemplazar',item),
                        button('Eliminar',async ()=>{
                            if (await SicratFeedback.confirm('¿Eliminar esta fotografía de la galería?',{confirm:'Eliminar'})) change('delete',item);
                        },'text-danger'));
                }
                card.append(tools);
                gallery.append(card);
            });
        };
        function view(item,crop=false) {
            const image = Object.assign(node('img'),{alt:'Fotografía completa',src:media(item.id)});
            const close = button('Volver a fotografías',()=>{
                reader.replaceChildren();
                actions.hidden=message.hidden=gallery.hidden=false;
                panel.scrollIntoView({block:'nearest'});
                gallery.querySelector('button')?.focus({preventScroll:true});
            });
            reader.classList.toggle('gallery-framing',crop);
            reader.replaceChildren(close,image);
            actions.hidden=message.hidden=gallery.hidden=true;
            if (crop) {
                const canvas = Object.assign(node('canvas'),{width:240,height:320});
                canvas.setAttribute('aria-label','Vista previa de la miniatura de perfil');
                image.alt='Composición completa de la fotografía';
                const settings = node('div',null,'person-crop-panel');
                const sliders = [['x','Horizontal',0,1,.5],['y','Vertical',0,1,.5],['zoom','Acercamiento',1,3,1]];
                const values = {};
                const draw = () => {
                    const {naturalWidth:w,naturalHeight:h} = image;
                    const height = Math.min(w*4/3,h)/values.crop_zoom, width = height*3/4;
                    const ctx = canvas.getContext('2d');
                    ctx.clearRect(0,0,240,320);
                    ctx.drawImage(image,(w-width)*values.crop_x,(h-height)*values.crop_y,width,height,0,0,240,320);
                };
                for (const [key,label,min,max,value] of sliders) {
                    const field = node('label',label);
                    const input = Object.assign(node('input'),{type:'range',min,max,value,step:.01});
                    values['crop_'+key] = value;
                    input.oninput = ()=>{values['crop_'+key] = +input.value; draw();};
                    field.append(input);
                    settings.append(field);
                }
                image.onload = draw;
                if (image.complete && image.naturalWidth) draw();
                const normal=node('figure',null,'gallery-image-frame');
                const thumbnail=node('figure',null,'gallery-image-frame');
                normal.append(node('figcaption','Foto completa'),image);
                thumbnail.append(node('figcaption','Miniatura de perfil'),canvas);
                reader.append(normal,thumbnail,settings,button('Guardar encuadre',()=>change('crop',item,values),'bg-primary text-white'));
            }
            reader.scrollIntoView({block:'nearest'});
            close.focus({preventScroll:true});
        }
        function fileButton(label,target,camera=false,multiple=false) {
            const input = Object.assign(node('input'),{type:'file',multiple,accept:limits.formats.map(f=>'image/'+f).join(',')});
            if (camera) input.setAttribute('capture','environment');
            input.hidden = true;
            const control = button(label,()=>input.click());
            input.onchange = () => {
                if (input.files.length) change(target ? 'replace' : 'add',target,{},Array.from(input.files));
                input.value='';
            };
            frame.append(input);
            return control;
        }
        async function change(action,target,options={},files=[]) {
            if (busy) return;
            busy = true;
            frame.inert = true;
            progress.hidden = !files.length;
            progress.value=0;
            let saved = 0;
            try {
                if (!files.length) await ui.request(path+'/photo','POST',{action,target:target.id,...options});
                for (const file of files) {
                    if (!frame.isConnected) break;
                    status.textContent = 'Procesando '+(saved+1)+' de '+files.length+'…';
                    const data = new FormData();
                    data.append('photo',await prepare(file,limits));
                    data.append('action',action);
                    if (target) data.append('target',target.id);
                    status.textContent = 'Subiendo '+(saved+1)+' de '+files.length+'…';
                    await $.ajax({url:homeURL+'/api/'+path+'/photo',type:'POST',data,processData:false,contentType:false,
                        xhr() {
                            const xhr = $.ajaxSettings.xhr();
                            xhr.upload.onprogress = event=>{
                                if (event.lengthComputable) progress.value=100*(saved+event.loaded/event.total)/files.length;
                            };
                            return xhr;
                        }
                    });
                    saved++;
                }
                gallery.hidden=false;
                await update();
            } catch (error) {
                if (saved) await update().catch(()=>{});
                status.textContent = (saved ? saved+' guardadas. ' : '')+(error.status===413 || error.status===0
                    ? 'El servidor rechazó la carga o se interrumpió la conexión. Prueba una foto más pequeña.'
                    : error.responseJSON?.message || error.message || 'Revisa el límite de carga del servidor.');
            } finally {
                busy = false;
                frame.inert = false;
                progress.hidden = true;
            }
        }
        try { await update(); }
        catch (error) { status.textContent=error.message; }
    }
    window.SicratGallery={mount,prepare,media};
})();

'use strict';

window.SicratWorkMap = {
    async render(work,target,selection) {
        const {app,geo,metrics}=work;
        const message=app.text('p','Consultando cobertura territorial…','ux-help');
        message.setAttribute('role','status');
        target.replaceChildren(message);
        let map=null,disposed=false,coverageCleanup;
        work.dispose(()=>{disposed=true;map?.remove();coverageCleanup?.();});
        const result=await app.api(geo('map'),'POST',selection);
        if (disposed) return;
        const cards=app.text('div','','events-indicators');
        const survey=app.entity==='encuestas';
        const entries=[['Registros seleccionados',result.totals.records,'layers']];
        if (!survey) entries.push(['Sedes registradas',result.totals.located,'map-pin'],['Actividades sin sede',result.totals.missing,'pin']);
        metrics(cards,entries);
        target.prepend(cards);
        message.textContent=result.coverage.length
            ? 'Cobertura publicada por municipio. Se reservan grupos inferiores a '+result.threshold+'.'
            : 'La selección no tiene cobertura territorial publicada para tu alcance.';
        if (result.coverage.length) {
            const table=app.text('div');
            target.append(table);
            app.table(table,[['Municipio o disponibilidad','name'],
                [survey ? 'Rango de capturas' : 'Rango de asignaciones',row=>row.minimum+'–'+row.maximum]],result.coverage);
            coverageCleanup=window.SicratMaps.publishedCoverage(target,result.coverage,path=>app.api(path));
        }
        if (!result.points.length) return;
        const canvas=app.text('div','','events-map-canvas');
        canvas.setAttribute('aria-label','Mapa de sedes públicas');
        const legend=app.text('ul','','events-map-key');
        target.append(app.text('h6','Sedes públicas'),canvas,legend);
        try {
            await window.SicratMaps.ready();
            if (disposed) return;
            map=window.SicratMaps.create(canvas,[23.6345,-102.5528],5);
            const bounds=[];
            for (const site of result.points) {
                const point=window.SicratMaps.coordinates(site.latitude,site.longitude);
                if (!point) continue;
                const content=app.text('div');
                content.append(app.text('strong',site.title),app.text('p',site.place));
                L.circleMarker(point,{radius:7,color:'#ffffff',weight:2,fillColor:'#0c5a9f',fillOpacity:1})
                    .bindPopup(content).addTo(map);
                legend.append(app.text('li',site.place+' · '+site.title));
                bounds.push(point);
                for (const credit of Array.isArray(site.attribution) ? site.attribution : []) {
                    try {
                        const href=new URL(credit.url);
                        if (href.protocol!=='https:') continue;
                        const link=app.text('a',credit.label || credit.name || href.hostname,'text-primary');
                        link.href=href.href; link.rel='noopener'; link.target='_blank';
                        content.append(link);
                    } catch {}
                }
            }
            if (bounds.length) map.fitBounds(bounds,{padding:[23,23],maxZoom:15,animate:false});
        } catch (error) {
            if (!disposed) message.textContent='No fue posible cargar el mapa de sedes.';
        }
    },

    async multi(work) {
        const {app,label,modal,geo,fields,actions,initial,change}=work;
        const content=app.text('div','','events-map-body');
        const chooser=window.SicratUI.accordion(app.text('details','','ux-section'),'Seleccionar registros','list-checks');
        chooser.open=true;
        const body=app.text('div');
        chooser.append(body);content.append(chooser);
        const buttons=actions(content);
        const output=app.text('div');
        content.append(output);
        const dialog=modal('Mapa de '+app.definition.title.toLowerCase(),content);
        let cleanup=null;
        dialog.addEventListener('close',()=>cleanup?.(),{once:true});
        const update=label('Consultar cobertura','map-pin',async()=>{
            cleanup?.();
            const selected=selector.state();
            change(selected);
            chooser.open=false;
            await this.render({...work,dispose:handler=>{if (dialog.open) cleanup=handler;else handler();}},output,selected);
        },'primary');
        update.disabled=true;
        buttons.append(update);
        const load=async data=>{
            const entries=await app.api(geo('choices'),'POST',data);
            return {...entries,rows:entries.rows.map(row=>({...row,
                detail:[row.numero_version ? 'Versión '+row.numero_version : app.label(row.modalidad),app.label(row.estado)].join(' · ')}))};
        };
        const selector=window.SicratEventSelection(app,body,{
            initial,availableTitle:app.definition.title+' disponibles',fields,
            available:(filters,offset)=>load({queries:[filters],offset}),
            selected:load,
            matches:(row,filter)=>(!filter.search || row.titulo.toLowerCase().includes(filter.search.toLowerCase()))
                && (!filter.state || row.estado===filter.state) && (!filter.mode || row.modalidad===filter.mode)
                && (!filter.from || row.fin?.slice(0,10)>=filter.from) && (!filter.to || row.inicio?.slice(0,10)<=filter.to),
            changed:count=>{update.disabled=!count; if (count!==null) change(selector.state());}
        });
        await selector.load();
    },

    edit(work) {
        const {app,row,geo,settingsForm}=work;
        let location,publicSite;
        const dialog=app.node('operation-settings-dialog');
        const form=settingsForm('Sede pública de la actividad',fields=>{
            app.field(fields,'place','Nombre de la sede pública','text',row.site?.lugar || '');
            publicSite=app.check(fields,'public_site','Confirmo que es una sede pública de una actividad administrativa');
            location=window.SicratEventMaps.location(app,fields,row.site,{sites:geo('sites'),title:'Ubicación de la actividad'});
        },values=>app.api(geo('site',row.uuid),'POST',{...values,...location.value(),public_site:publicSite.checked ? 1 : 0,version:row.version}),'Guardar sede');
        dialog.addEventListener('close',()=>form.querySelector('.person-map-section')?.disposeEventLocation?.(),{once:true});
    }
};

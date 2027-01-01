'use strict';
const assert=require('node:assert/strict');const fs=require('node:fs');const path=require('node:path');
module.exports=async function({base,directory,call,evaluate,waitFor,navigate,pause}){
	let checks=0;const fixtures=JSON.parse(fs.readFileSync(path.join(directory,'phase6-fixtures.json'),'utf8'));
	await navigate('/autenticacion/');await waitFor('document.querySelector("meta[name=csrf-token]")');
	const login=await evaluate(`(async()=>{const token=document.querySelector('meta[name="csrf-token"]').content;return (await fetch('/api/auth/login',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({username:'administrador',password:' nueva contraseña '})})).status;})()`);assert.equal(login,200);checks++;
	await navigate('/');await waitFor('document.querySelector("meta[name=csrf-token]")');
	assert.equal(await evaluate(`(async()=>{const token=document.querySelector('meta[name="csrf-token"]').content;return (await fetch('/api/auth/election',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({process:${JSON.stringify(fixtures.election)}})})).status;})()`),200);checks++;
	const tabs={finanzas:['resumen','presupuestos','gastos','anticipos','reembolsos','ingresos','aportaciones','pagos','flujo','categorias','cuentas','metodos','politicas','transferencias'],inventario:['resumen','articulos','existencias','movimientos','almacenes','categorias_inventario','origenes']};
	const {captureLayouts}=require('./interface-consolidation-browser.js');
	for (const module of Object.keys(tabs)) {
		await navigate('/resources/?module='+module);
		await waitFor('window.SicratResources?.initialized && document.querySelector(".ux-metric-value")');
		assert.equal(await evaluate(`(async()=>{
			const app=SicratResources;
			const {cards}=await app.api('resources/summary?module='+app.module);
			const values=[...document.querySelectorAll('.ux-metric')].map(card=>[
				card.querySelector('.ux-metric-heading span').textContent,
				card.querySelector('.ux-metric-value').textContent
			]);
			return JSON.stringify(values)===JSON.stringify(cards.map(card=>[card.label,card.monetary ? app.moneyText(card.value) : String(card.value)]));
		})()`),true);
		checks++;
		checks+=await captureLayouts({call,evaluate,directory},module+'-resumen','#resources-tabs');
		const contrast=await evaluate(`(()=>{
			const root=document.documentElement, original=root.dataset.theme;
			const canvas=document.createElement('canvas');
			const pixel=canvas.getContext('2d',{willReadFrequently:true});
			const rgba=value=>{
				pixel.clearRect(0,0,1,1);
				pixel.fillStyle=value;
				pixel.fillRect(0,0,1,1);
				const [r,g,b,a]=pixel.getImageData(0,0,1,1).data;
				return [r,g,b,a/255];
			};
			function background(node){
				const [r,g,b,alpha=1]=rgba(getComputedStyle(node).backgroundColor);
				if(alpha===1)return [r,g,b];
				const below=node.parentElement ? background(node.parentElement) : [255,255,255];
				return [r,g,b].map((value,index)=>value*alpha+below[index]*(1-alpha));
			}
			function luminance(color){
				const [r,g,b]=color.slice(0,3).map(value=>{
					const channel=value/255;
					return channel<=.04045 ? channel/12.92 : ((channel+.055)/1.055)**2.4;
				});
				return .2126*r+.7152*g+.0722*b;
			}
			const result=['light','dark'].map(theme=>{
				root.dataset.theme=theme;
				const controls=document.querySelectorAll('#resources-tabs button,.ux-metric-heading > span:first-child,.ux-metric-value');
				return [theme,Math.min(...[...controls].map(node=>{
					const foreground=luminance(rgba(getComputedStyle(node).color)), behind=luminance(background(node));
					return (Math.max(foreground,behind)+.05)/(Math.min(foreground,behind)+.05);
				}))];
			});
			root.dataset.theme=original;
			return result;
		})()`);
		for(const [theme,ratio] of contrast){assert.ok(ratio>=4.5,module+' '+theme+' contraste de texto '+ratio.toFixed(2));checks++;}
		await evaluate('document.getElementById("resources-tab-resumen").focus()');
		for(const type of ['keyDown','keyUp']) await call('Input.dispatchKeyEvent',{type,key:'ArrowRight',code:'ArrowRight',windowsVirtualKeyCode:39});
		await waitFor('SicratResources.entity==='+JSON.stringify(tabs[module][1])+' && document.activeElement.getAttribute("aria-selected")==="true"');
		assert.equal(await evaluate('document.activeElement.matches(":focus-visible") && getComputedStyle(document.activeElement).outlineStyle!=="none"'),true);
		assert.equal(await evaluate('[...document.querySelectorAll("#resources-tabs button")].filter(button=>button.tabIndex===0).length'),1);
		checks+=2;
	}
	for(const [profile,width,height] of [['desktop',1440,1000],['tablet',768,1024],['mobile',390,844],['compacto',320,900]]){
		await call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
		for(const [module,entities] of Object.entries(tabs)){
			await navigate('/resources/?module='+module);await waitFor(`window.SicratResources?.module===${JSON.stringify(module)} && window.SicratResources.initialized`);await pause(100);
			assert.equal(await evaluate('document.getElementById("resources-message").textContent'),'');checks++;
			await waitFor('document.getElementById("electoral-context-select").value==='+JSON.stringify(fixtures.election));assert.ok(await evaluate('document.getElementById("electoral-context-select").options.length>1'));checks++;
			assert.equal(await evaluate('getComputedStyle(document.querySelector("main")).paddingTop'),'16px');checks++;
			for(const entity of entities){await evaluate(`window.SicratResources.navigate(${JSON.stringify(entity)})`);await pause(30);assert.equal(await evaluate('window.SicratResources.entity'),entity);checks++;assert.equal(await evaluate('document.getElementById("resources-message").textContent'),'');checks++;assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'));checks++;assert.ok(await evaluate(`document.querySelector('[data-entity=${entity}]').getAttribute('aria-selected')==='true'`));checks++;}
			await evaluate(`window.SicratResources.navigate(${JSON.stringify(module==='finanzas' ? 'gastos' : 'movimientos')})`);
			const screen=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(directory,'phase6-'+module+'-'+profile+'.png'),Buffer.from(screen.data,'base64'),{mode:0o600});
		}
	}
	await call('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
	await navigate('/resources/?module=finanzas&tab=gastos');await waitFor('window.SicratResources?.initialized && window.SicratResources.entity==="gastos"');
	await evaluate('document.getElementById("resources-new").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');checks++;
	assert.equal(await evaluate('document.querySelector("#resources-dialog input[name=monto]").inputMode'),'decimal');checks++;
	assert.ok(await evaluate('Array.from(document.querySelectorAll("#resources-dialog select")).every(select=>Array.from(select.options).every(option=>!/^\\d+$/.test(option.textContent)))'));checks++;
	await evaluate(`(()=>{const form=document.querySelector('#resources-dialog form');form.elements.concepto.value='Gasto desde Chrome Fase 6';form.elements.monto.value='125.55';form.elements.proveedor.value='Proveedor administrativo';const select=Array.from(form.querySelectorAll('select')).find(select=>Array.from(select.options).some(option=>option.value===${JSON.stringify(fixtures.category)}));select.value=${JSON.stringify(fixtures.category)};select.dispatchEvent(new Event('change',{bubbles:true}));form.requestSubmit();})()`);
	await waitFor('!document.getElementById("resources-dialog").open && document.getElementById("resources-content").textContent.includes("Gasto desde Chrome Fase 6")');checks++;
	await evaluate(`window.SicratResources.open(${JSON.stringify(fixtures.expense)})`);await waitFor('document.getElementById("resources-detail").open && document.getElementById("resources-detail-content").textContent.includes("Disponible")===false');checks++;
	await evaluate('window.SicratResources.detailSelect("acciones")');await waitFor('document.getElementById("resources-detail-content").textContent.includes("Registrar pago")');checks++;
	await evaluate('window.SicratResources.detailSelect("historial")');await waitFor('document.querySelectorAll("#resources-detail-content tbody tr").length>0');checks++;

	await evaluate('window.SicratResources.detailSelect("acciones")');
	// Un pago real en el formulario modifica el saldo; un exceso muestra el rechazo del backend.
	await evaluate(`Array.from(document.querySelectorAll('#resources-detail-content button')).find(button=>button.textContent==='Registrar pago').click()`);await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');
	const selectReference=async(reference)=>{
        const present=await evaluate(`Array.from(document.querySelectorAll('#resources-dialog select')).some(select=>Array.from(select.options).some(option=>option.value===${JSON.stringify(reference)}))`);
        if(!present){
            const code=await evaluate(`(async()=>{const result=await window.SicratResources.api('resources/options?tipo=personas&permiso=finanzas.anticipos.crear&reference='+${JSON.stringify(reference)});return result.rows[0].codigo_persona;})()`);
            await evaluate(`(()=>{const picker=document.querySelector('#resources-dialog select[aria-label=Beneficiario]').closest('.op-picker');picker.querySelector('input[type=search]').value=${JSON.stringify(code)};picker.querySelector('input[type=search]').dispatchEvent(new Event('input'));})()`);
            const option="document.querySelector('#resources-dialog select[aria-label=Beneficiario]').closest('.op-picker').querySelector('[role=option]')";
            await waitFor(option+'?.textContent.includes('+JSON.stringify(code)+')');
            await evaluate(option+'.click()');
        }
        return evaluate(`(()=>{const select=Array.from(document.querySelectorAll('#resources-dialog select')).find(select=>Array.from(select.options).some(option=>option.value===${JSON.stringify(reference)}));if(!select)throw new Error('Referencia descriptiva ausente');select.value=${JSON.stringify(reference)};select.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    };
	await selectReference(fixtures.account);await selectReference(fixtures.method);await evaluate('document.querySelector("#resources-dialog input[name=monto]").value="1.01";document.querySelector("#resources-dialog form").requestSubmit()');await waitFor('!document.getElementById("resources-dialog").open && window.SicratResources.current.pagado==="20001.01"');checks++;
	await evaluate('window.SicratResources.detailSelect("acciones")');await evaluate(`Array.from(document.querySelectorAll('#resources-detail-content button')).find(button=>button.textContent==='Registrar pago').click()`);await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');await selectReference(fixtures.account);await selectReference(fixtures.method);await evaluate('document.querySelector("#resources-dialog input[name=monto]").value="15000.00";document.querySelector("#resources-dialog form").requestSubmit()');await waitFor('document.getElementById("resources-dialog").textContent.includes("excede el saldo")');checks++;
	await evaluate('document.getElementById("resources-dialog").close();document.getElementById("resources-detail").close();window.SicratResources.navigate("presupuestos")');await evaluate('document.getElementById("resources-new").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');assert.ok(await evaluate('Array.from(document.querySelector("#resources-dialog select[name=registro_ambito]").options).some(option=>option.value==="organizacion")'));checks++;
	await evaluate('document.getElementById("resources-dialog").close();window.SicratResources.navigate("anticipos")');await evaluate('document.getElementById("resources-new").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');await selectReference(fixtures.person);await evaluate('document.querySelector("#resources-dialog input[name=concepto]").value="Anticipo desde Chrome";document.querySelector("#resources-dialog input[name=monto]").value="25.00";document.querySelector("#resources-dialog input[name=vence]").value=new Date().toISOString().slice(0,10);document.querySelector("#resources-dialog form").requestSubmit()');await waitFor('!document.getElementById("resources-dialog").open && document.getElementById("resources-content").textContent.includes("Anticipo desde Chrome")');checks++;
	await evaluate('window.SicratResources.navigate("reembolsos")');await evaluate('document.getElementById("resources-new").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');assert.ok(await evaluate('document.querySelector("#resources-dialog input[name=solicitado]") && !document.querySelector("#resources-dialog input[name=vence]")'));checks++;await evaluate('document.getElementById("resources-dialog").close()');
	await evaluate('document.getElementById("resources-detail").close();window.SicratResources.navigate("politicas")');await evaluate(`window.SicratResources.open(${JSON.stringify(fixtures.policy)})`);await evaluate('window.SicratResources.detailSelect("acciones")');await evaluate('document.querySelector("#resources-detail-content button").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');checks++;
	await evaluate('document.querySelector("#resources-dialog select[name=modo]").value="todos";document.querySelector("#resources-dialog select[name=modo]").dispatchEvent(new Event("change",{bubbles:true}))');await waitFor('document.querySelector("#resources-dialog [aria-label=Aprobador]")?.options.length>1');checks++;
	assert.ok(await evaluate('document.getElementById("resources-dialog").scrollHeight>0'));checks++;await evaluate('const type=document.querySelector("#resources-dialog select[name^=tipo_aprobador]");type.value="rol";type.dispatchEvent(new Event("change",{bubbles:true}))');await waitFor('Array.from(document.querySelectorAll("#resources-dialog select option")).some(option=>option.value==="administrador")');checks++;
	const policyScreen=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(directory,'phase6-politica-desktop.png'),Buffer.from(policyScreen.data,'base64'),{mode:0o600});
	await evaluate('document.getElementById("resources-dialog").close();document.getElementById("resources-detail").close()');
	await call('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});await navigate('/resources/?module=inventario&tab=movimientos');await waitFor('window.SicratResources?.initialized && window.SicratResources.module==="inventario"');await evaluate('document.getElementById("resources-new").click()');await waitFor('document.querySelector("#resources-dialog button[type=submit]")?.disabled===false');
	assert.ok(await evaluate('document.getElementById("resources-dialog").getBoundingClientRect().right<=innerWidth+2'));checks++;
	assert.ok(await evaluate('getComputedStyle(document.getElementById("resources-dialog")).overflowY==="auto"'));checks++;
	const mobileForm=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(directory,'phase6-movimiento-mobile.png'),Buffer.from(mobileForm.data,'base64'),{mode:0o600});
	await evaluate('document.getElementById("resources-dialog").close()');
	await navigate('/autenticacion/');const reviewer=await evaluate(`(async()=>{const token=document.querySelector('meta[name="csrf-token"]').content;return (await fetch('/api/auth/login',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({username:'fase5-1',password:'Fase5 prueba segura'})})).status;})()`);assert.equal(reviewer,200);checks++;
	await navigate('/resources/?module=finanzas&tab=gastos&record='+fixtures.pending_expense);await waitFor('window.SicratResources?.initialized && document.getElementById("resources-detail").open');await evaluate(`window.SicratResourceDetails.approval(window.SicratResources,${JSON.stringify(fixtures.pending_approval)})`);await waitFor('document.querySelector("#resources-dialog select[name=approved]")');assert.ok(await evaluate('document.querySelector("#resources-dialog tbody").textContent.includes("Bruno")'));checks++;await evaluate('document.querySelector("#resources-dialog textarea[name=reason]").value="Comprobación real desde Chrome";document.querySelector("#resources-dialog form").requestSubmit()');await waitFor('!document.getElementById("resources-dialog").open && window.SicratResources.current.estado==="aprobado"');checks++;
	await navigate('/autenticacion/');await evaluate(`(async()=>{const token=document.querySelector('meta[name="csrf-token"]').content;await fetch('/api/auth/login',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({username:'administrador',password:' nueva contraseña '})});})()`);await navigate('/');await evaluate(`(async()=>{const token=document.querySelector('meta[name="csrf-token"]').content;await fetch('/api/auth/election',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({process:${JSON.stringify(fixtures.election)}})});const organization=${JSON.stringify(fixtures.organization)};return (await fetch('/api/organizations/'+organization+'/modules/finanzas',{method:'PUT',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify({selected:0})})).status;})()`).then(status=>{assert.equal(status,200);checks++;});
	await navigate('/resources/?module=finanzas&tab=gastos&record='+fixtures.expense);await waitFor('window.SicratResources?.initialized');assert.ok(await evaluate('document.getElementById("resources-mode").textContent.includes("deshabilitado") && !document.getElementById("resources-detail").open && document.getElementById("resources-new").hidden'));checks++;
	console.log('Fase 6 Chrome: '+checks+' comprobaciones correctas.');return checks;
};

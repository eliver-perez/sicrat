'use strict';

window.SicratSearch = (() => {
    let sequence=0;
    const fold=text=>String(text).normalize('NFD').replace(/\p{M}/gu,'').toLowerCase();

    function highlight(option,text,query) {
        const term=fold(query.trim());
        const start=term ? fold(text).indexOf(term) : -1;
        if (start<0) {option.textContent=text;return;}
        const mark=document.createElement('mark');
        mark.textContent=text.slice(start,start+term.length);
        option.append(text.slice(0,start),mark,text.slice(start+term.length));
    }

    function connect(input,title,load,choose,{clear=()=>{},query=()=>input.value,delay=220,error}={}) {
        const list=document.createElement('div');
        list.className='sicrat-options';
        list.id='sicrat-options-'+(++sequence);
        list.setAttribute('role','listbox');
        list.setAttribute('aria-label',title);
        const anchor=document.createElement('span');
        anchor.className='sicrat-search-anchor';
        input.before(anchor);
        anchor.append(input,list);
        input.autocomplete='off';
        input.setAttribute('role','combobox');
        input.setAttribute('aria-label',title);
        input.setAttribute('aria-autocomplete','list');
        input.setAttribute('aria-controls',list.id);
        let timer,version=0,active=-1;
        function close() {
            clearTimeout(timer);
            timer=null;
            version++;
            list.hidden=true;
            list.replaceChildren();
            active=-1;
            input.removeAttribute('aria-busy');
            input.setAttribute('aria-expanded','false');
            input.removeAttribute('aria-activedescendant');
        }
        function append(label,callback,term='') {
            const item=document.createElement('div');
            item.id=list.id+'-'+list.childElementCount;
            item.setAttribute('role','option');
            item.setAttribute('aria-selected','false');
            highlight(item,label,term);
            item.onmousedown=event=>event.preventDefault();
            item.onclick=event=>{event.preventDefault();callback();};
            list.append(item);
        }
        async function show(term=query(),offset=0) {
            clearTimeout(timer);
            timer=null;
            const request=++version;
            input.setAttribute('aria-busy','true');
            try {
                const result=await load(term,offset);
                if (request!==version || !input.isConnected) return;
                if (!result) {close();return;}
                if (!offset) {
                    list.replaceChildren();
                    list.scrollTop=0;
                    active=-1;
                    input.removeAttribute('aria-activedescendant');
                } else list.lastElementChild?.remove();
                for (const row of result.rows) append(row.label,()=>{close();choose(row);},term);
                if (result.next) append('Más resultados',()=>show(term,result.next));
                if (!list.childElementCount) list.textContent='Sin coincidencias';
                list.hidden=false;
                const bounds=input.getBoundingClientRect();
                const below=innerHeight-bounds.bottom;
                list.classList.toggle('opens-above',below<list.offsetHeight && bounds.top>below);
                input.setAttribute('aria-expanded','true');
            } catch (e) {
                if (request===version) {close();error?.(e);}
            } finally {
                if (request===version) input.removeAttribute('aria-busy');
            }
        }
        close();
        input.onfocus=()=>show();
        input.onclick=()=>{if(list.hidden) show();};
        input.oninput=()=>{
            close();
            clear();
            timer=setTimeout(()=>show(),delay);
        };
        input.onblur=()=>setTimeout(()=>{if(document.activeElement!==input) close();},150);
        input.onkeydown=event=>{
            if (event.key==='Escape') {
                if (!list.hidden || timer || input.hasAttribute('aria-busy')) {event.preventDefault();event.stopPropagation();close();}
                return;
            }
            if (!['ArrowDown','ArrowUp','Enter'].includes(event.key) || event.isComposing) return;
            event.preventDefault();
            event.stopPropagation();
            if (list.hidden) {show();return;}
            const options=list.querySelectorAll('[role=option]');
            if (!options.length) return;
            if (event.key==='Enter') {options[Math.max(active,0)].click();return;}
            active=event.key==='ArrowDown' ? Math.min(options.length-1,active+1) : active<0 ? options.length-1 : Math.max(0,active-1);
            options.forEach((node,index)=>{
                node.classList.toggle('is-active',index===active);
                node.setAttribute('aria-selected',String(index===active));
            });
            input.setAttribute('aria-activedescendant',options[active].id);
            options[active].scrollIntoView({block:'nearest'});
        };
        return {show,close};
    }
    return {connect,fold};
})();

// Real Chrome + isolated MySQL/storage from serve_dictation_lot5_browser.php --automated only.
const fs = require('node:fs');
const origin = 'http://127.0.0.1:8815';
const cdp = 'http://127.0.0.1:8816';
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
(async () => {
    const tab = await fetch(`${cdp}/json/new?about:blank`, {method:'PUT'}).then(r=>r.json());
    const ws = new WebSocket(tab.webSocketDebuggerUrl);
    await new Promise(resolve=>ws.addEventListener('open',resolve,{once:true}));
    let sequence=0, allowLeave=false;
    const pending=new Map(), errors=[], dialogs=[];
    const send=(method,params={})=>new Promise((resolve,reject)=>{
        const id=++sequence;
        const timer=setTimeout(()=>{pending.delete(id);reject(Error('CDP timeout: '+method));},20000);
        pending.set(id,{resolve,reject,timer});ws.send(JSON.stringify({id,method,params}));
    });
    ws.addEventListener('message',event=>{
        const data=JSON.parse(event.data);
        if(data.method==='Page.javascriptDialogOpening') { dialogs.push(data.params.type);send('Page.handleJavaScriptDialog',{accept:allowLeave}).catch(()=>{}); }
        if(data.method==='Runtime.exceptionThrown') errors.push(data.params.exceptionDetails.exception?.description||data.params.exceptionDetails.text);
        if(data.id&&pending.has(data.id)) { const item=pending.get(data.id);pending.delete(data.id);clearTimeout(item.timer);data.error?item.reject(Error(data.error.message)):item.resolve(data.result); }
    });
    const evaluate=async expression=>{
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails) throw Error(result.exceptionDetails.exception?.description||result.exceptionDetails.text);
        return result.result.value;
    };
    const wait=async expression=>{
        for(let i=0;i<150;i++) { try {if(await evaluate(`Boolean(${expression})`))return;} catch(error){if(!/context|document|Cannot read properties of null/i.test(error.message))throw error;} await delay(100); }
        throw Error('Timeout: '+expression+'\n'+await evaluate('document.body.innerText.slice(-3000)'));
    };
    const check=async(expression,label)=>{if(!await evaluate(expression))throw Error(label);console.log('OK '+label);};
    const click=async selector=>{
        await evaluate(`document.querySelector(${JSON.stringify(selector)}).scrollIntoView({block:'center',behavior:'instant'})`);await delay(150);
        const point=await evaluate(`(()=>{const r=document.querySelector(${JSON.stringify(selector)}).getBoundingClientRect();return{x:r.x+r.width/2,y:r.y+r.height/2}})()`);
        await send('Input.dispatchMouseEvent',{type:'mousePressed',button:'left',clickCount:1,...point});
        await send('Input.dispatchMouseEvent',{type:'mouseReleased',button:'left',clickCount:1,...point});
    };
    const field=async value=>evaluate(`(()=>{const el=document.querySelector('#dictation-copy');el.value=${JSON.stringify(value)};el.dispatchEvent(new Event('input',{bubbles:true}));})()`);
    const saved=()=>wait(`document.querySelector('#dictation-save').textContent==='Enregistré'`);
    const ready=()=>wait(`document.querySelector('#dictation-copy') && !document.querySelector('#dictation-copy').disabled`);
    const reload=async()=>{
        await evaluate('window.oldDocument=true'); await send('Page.reload');
        await wait('!window.oldDocument');await ready();
    };
    const button=action=>`[data-action="dictation-writing#${action}"]`;
    const icons = label => check(`[['fullButton','complete'],['playButton','writing']].every(([name,track])=>{
        const btn=document.querySelector('[data-dictation-writing-target="'+name+'"]');const audio=document.querySelector('[data-dictation-writing-target="'+track+'"]');
        const playing=!audio.paused&&!audio.ended;const icon=btn.querySelector('[data-audio-icon]');
        return icon&&icon.getAttribute('aria-hidden')==='true'&&icon.classList.contains('bi-pause-fill')===playing&&icon.classList.contains('bi-play-fill')===!playing&&btn.title===btn.getAttribute('aria-label')&&btn.title.startsWith(playing?'Mettre en pause':'Lire');
    })`, label);
    const keypress = async (key,code,modifiers,vk) => {
        await send('Input.dispatchKeyEvent',{type:key==='Enter'?'keyDown':'rawKeyDown',key,code,modifiers,windowsVirtualKeyCode:vk,...(key==='Enter'?{text:'\r'}:{})});
        await send('Input.dispatchKeyEvent',{type:'keyUp',key,code,modifiers,windowsVirtualKeyCode:vk});
    };
    const phase = state => wait(`document.querySelector('[data-dictation-writing-phase-value]')?.dataset.dictationWritingPhaseValue===${JSON.stringify(state)} && !document.querySelector('#dictation-copy').disabled`);
    const begin = async id => {
        await send('Page.navigate',{url:origin+'/dictees/'+id});
        await wait(`document.querySelector('form[action$="/commencer"]')`);
        await click('form[action$="/commencer"] button');await ready();
    };
    const intercept = async (suffix, lose=false) => evaluate(`
        window.realFetch=window.realFetch||window.fetch;window.calls=[];window.release=null;window.held=null;window.once=true;
        window.fetch=async(...args)=>{
            if(!args[1]?.body)return window.realFetch(...args);
            const call={url:args[0],body:JSON.parse(args[1].body)};window.calls.push(call);
            const response=await window.realFetch(...args);call.status=response.status;call.data=await response.clone().json();
            if(window.once&&String(args[0]).endsWith(${JSON.stringify(suffix)})){
                window.once=false;window.held=call;await new Promise(resolve=>window.release=resolve);
                if(${lose})throw Error('Response lost after real commit');
            }return response;
        };`);
    const completed = () => wait("document.querySelector('#dictation-final-copy') && document.querySelector('#dictation-corrected-text')");
    const reference = process.argv[3] ? JSON.parse(fs.readFileSync(process.argv[3], 'utf8')).reference : fs.readFileSync(require('node:path').join(__dirname, '../Fixtures/Dictation/module-126.txt'), 'utf8').trim();
    const partial = reference.replace('chaque mot', 'chaques mots');
    const initial = partial.replace('interrogeant', 'interogeant').replace('peut-être', 'peut être').replace('pollueront', 'polueront');
    try {
        await send('Page.enable'); await send('Runtime.enable');
        await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
        await begin(1);
        await field(initial); await saved(); await click(button('submit')); await phase('self_correction');
        await check("document.querySelector('.dictation-summary').textContent.includes('96,0 %')", '5 erreurs sur 126 mots');
        await click('.dictation-issue');
        await check("document.activeElement.id === 'dictation-copy'", 'sélection au clavier dans la copie');
        await keypress('F8','F8',0,119);
        await click(button('next')); await icons('lecteur et segment suivant');
        await intercept('/enregistrer', true); await field(partial); await wait('window.release');
        const link = await evaluate("Array.from(document.querySelectorAll('a[target=_blank]')).find(a => a.offsetWidth && a.rel === 'noopener').href");
        await check("document.querySelector('#dictation-save').textContent !== 'Enregistré'", 'confirmation serveur en attente');
        await click('a[target=_blank]:not(.d-lg-none)');
        await wait("document.querySelector('#dictation-copy').value === "+JSON.stringify(partial));
        const tabs = await fetch(cdp+'/json/list').then(r=>r.json());
        if (!tabs.some(t=>t.url===link)) throw Error('Module ciblé absent du nouvel onglet');
        await evaluate('window.release()');
        await wait("!document.querySelector('[data-dictation-writing-target=retry]').hidden");
        await click(button('retry')); await saved(); await reload();
        await check("document.querySelector('#dictation-copy').value === "+JSON.stringify(partial), 'copie conservée après échec puis confirmation');
        await click(button('submit')); await completed();
        await wait("document.querySelectorAll('#dictation-final-copy span.dictation-issue').length === 2");
        await check("document.querySelector('.dictation-summary').textContent.includes('98,4 %') && Array.from(document.querySelectorAll('#dictation-final-copy .dictation-issue'), n=>n.textContent).join(' ') === 'chaques mots' && !document.querySelector('#dictation-final-copy button')", 'bilan définitif et repères en lecture seule');
        await check("document.querySelector('#dictation-corrected-text').textContent === "+JSON.stringify(reference), 'texte corrigé intégral');
        await send('Page.reload'); await completed();
        const out = process.argv[2];
        if (out && out !== '-') {
            fs.mkdirSync(out,{recursive:true});
            for (const [device,width,height] of [['bureau',1440,1080],['mobile',390,844]]) {
                await send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:device==='mobile'});
                for (const theme of ['light','dark']) {
                    await evaluate("document.documentElement.setAttribute('data-bs-theme',"+JSON.stringify(theme)+")");
                    await delay(200);
                    const layout = await send('Page.getLayoutMetrics');
                    const shot = await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,clip:{x:0,y:0,width,height:layout.cssContentSize.height,scale:1}});
                    fs.writeFileSync(require('node:path').join(out,device+'-'+theme+'.png'),Buffer.from(shot.data,'base64'));
                }
            }
        }
        await click('form[action$="/refaire"] button'); await ready();
        await check("document.querySelector('#dictation-copy').value === '' && !document.querySelector('#dictation-corrected-text')", 'nouvel essai vide');
        await field(reference); await saved(); await click(button('submit')); await completed();
        await check("document.querySelector('main').textContent.includes('Bravo, votre dictée est sans faute !') && document.querySelectorAll('nav[aria-labelledby=\"dictation-history-title\"] a').length === 2", 'corrigé immédiat et historique');
        if(errors.length) throw Error(errors.join('\n'));
    } finally {
        allowLeave=true;await send('Page.close').catch(()=>{});ws.close();
        for(const item of pending.values())clearTimeout(item.timer);
    }
})().catch(error=>{console.error(error);process.exitCode=1;});

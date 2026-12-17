/** SNAPSMACK_EOF_HEADER: full frontend workflow and real CMS gate checks. */
const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const http=require('node:http');
const {execFileSync}=require('node:child_process');
const root=path.resolve(__dirname,'..');
const out=path.resolve(root,'../../.codex-temp/ohsnap-031-tests');
fs.mkdirSync(out,{recursive:true});
const mime={'.html':'text/html','.js':'text/javascript','.css':'text/css','.png':'image/png'};
const server=http.createServer((req,res)=>{
    const file=path.resolve(root,'src','.'+decodeURIComponent(new URL(req.url,'http://localhost').pathname));
    if(!file.startsWith(path.join(root,'src')+path.sep)){res.writeHead(403).end();return;}
    fs.readFile(file,(err,data)=>{if(err){res.writeHead(404).end();return;}res.setHeader('Content-Type',mime[path.extname(file)]||'application/octet-stream');res.end(data);});
});
(async()=>{
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const browser=await chromium.launch({headless:true,channel:process.env.OHSNAP_TEST_BROWSER || 'msedge'});
    const page=await browser.newPage({viewport:{width:1440,height:1000}}), errors=[];
    page.on('pageerror',err=>errors.push(err.message));
    await page.addInitScript(()=>{
        window.__test={files:{},exports:[],confirm:true,calls:[],aiRequests:[]};
        window.__TAURI__={core:{invoke:async(cmd,args)=>{
            window.__test.calls.push(cmd);
            if(cmd==='shared_profiles')return Array.from({length:30},(_,i)=>({name:`Fixture site ${i+1}`,url:`https://fixture-${i+1}.invalid`}));
            if(cmd==='vault_get')return null;
            if(cmd==='vault_set'||cmd==='vault_delete')return;
            if(cmd==='confirm_action')return window.__test.confirm;
            if(cmd==='plugin:dialog|save')return args.options.defaultPath;
            if(cmd==='plugin:dialog|open')return window.__test.openPath || Object.keys(window.__test.files)[0];
            if(cmd==='save_project'){window.__test.files[args.path]=args.content;return;}
            if(cmd==='load_project')return window.__test.files[args.path];
            if(cmd==='export_shareable_package'){window.__test.exports.push(args);return;}
            throw new Error('Unexpected native command '+cmd);
        }}};
        const original=window.fetch;
        window.fetch=async(url,options)=>{
            if(String(url).includes('api.anthropic.com')){
                window.__test.aiRequests.push(JSON.parse(options.body));
                if(window.__test.badAI)return new Response(JSON.stringify({content:[{text:'{bad json'}]}),{status:200});
                return new Response(JSON.stringify({content:[{text:JSON.stringify({overrides:{'--bg-page':'#17212b','--grid-gap':'28px'},user_css:'.thumb-container { border: 2px solid #b9e678; padding: 10px; }',required_scripts:[],required_styles:[],summary:'A blue gallery with framed photographs'})}]}),{status:200});
            }
            return original(url,options);
        };
        window.alert=message=>{window.__test.lastAlert=String(message);};
    });
    const results=[];
    try {
        await page.goto(`http://127.0.0.1:${server.address().port}/index.html`);
        await page.waitForTimeout(100);
        const start=await page.locator('#btn-new-offline').boundingBox();assert.ok(start.y>=0&&start.y+start.height<1000,'Start controls must remain visible with a large shared fleet.');
        await page.click('#btn-new-offline');
        await page.waitForFunction(()=>document.querySelector('#preview-frame').contentDocument?.querySelector('[data-preview-site]'));
        assert.equal(await page.locator('#preview-frame').getAttribute('sandbox'),'allow-same-origin');
        // SS-2025: Help floated over Push and Settings. Every toolbar control must be the thing under its own middle and right edge.
        for(const width of [1920,1440,1024]){
            await page.setViewportSize({width,height:1000});
            assert.deepEqual(await page.evaluate(()=>[...document.querySelectorAll('.toolbar button')].filter(el=>{
                const r=el.getBoundingClientRect();
                return [r.left+r.width/2,r.right-3].some(x=>!el.contains(document.elementFromPoint(x,r.top+r.height/2)));
            }).map(el=>el.id)),[],`Nothing may cover a toolbar button at ${width}.`);
        }
        await page.setViewportSize({width:1440,height:1000});
        await page.click('#btn-help');assert.equal(await page.locator('#ohsnap-help-modal').isVisible(),true);
        await page.keyboard.press('Escape');assert.equal(await page.locator('#ohsnap-help-modal').isVisible(),false);
        assert.deepEqual(await page.evaluate(()=>{
            const doc=document.querySelector('#preview-frame').contentDocument;
            return Object.entries(OhSnapPolicy.definitions(window.OH_SNAP_CONTRACT.modes.SMACKONEOUT.variables)).filter(([key,meta])=>getComputedStyle(doc.documentElement).getPropertyValue(key).trim()!==String(meta.default)+(meta.unit||'')).map(([key])=>key);
        }),[],'Control defaults must match exported starter CSS.');
        await page.evaluate(()=>OhSnapSettings.save({ai_provider:'claude',claude_key:'fake-test-key'}));
        await page.click('#btn-ai-toggle');await page.fill('#ai-input','Make a blue editorial gallery with framed images.');await page.click('#btn-ai-send');
        await page.waitForFunction(()=>window.__test.aiRequests.length===1&&!document.querySelector('#btn-ai-send').disabled);
        assert.equal(await page.evaluate(()=>OhSnapProject.current().overrides['--bg-page']),'#17212b');
        assert.match(await page.evaluate(()=>OhSnapProject.current().user_css),/border: 2px/);
        results.push('AI proposal applied through actual UI, with current design/markup context');
        await page.fill('#ai-input','Increase that spacing a little.');await page.click('#btn-ai-send');
        await page.waitForFunction(()=>window.__test.aiRequests.length===2&&!document.querySelector('#btn-ai-send').disabled);
        const second=await page.evaluate(()=>window.__test.aiRequests[1]);assert.equal(second.messages.length,3);assert.match(second.system,/#17212b/);
        results.push('AI follow-up includes conversation and current CSS');
        const beforeCancel=await page.evaluate(()=>JSON.stringify(OhSnapProject.current().overrides));
        await page.evaluate(()=>{window.__test.confirm=false;});
        await page.fill('#ai-input','Another change');await page.click('#btn-ai-send');
        await page.waitForFunction(()=>window.__test.aiRequests.length===3&&!document.querySelector('#btn-ai-send').disabled);
        assert.equal(await page.evaluate(()=>JSON.stringify(OhSnapProject.current().overrides)),beforeCancel);
        await page.evaluate(()=>{window.__test.confirm=true;});results.push('AI cancellation preserves design');
        await page.evaluate(()=>{window.__test.badAI=true;});
        await page.fill('#ai-input','A deliberately malformed response test');await page.click('#btn-ai-send');
        await page.waitForFunction(()=>window.__test.aiRequests.length===4&&!document.querySelector('#btn-ai-send').disabled);
        assert.equal(await page.evaluate(()=>JSON.stringify(OhSnapProject.current().overrides)),beforeCancel);
        assert.match(await page.locator('.ai-msg-error').last().textContent(),/(no|invalid) design JSON/);
        await page.evaluate(()=>{window.__test.badAI=false;});results.push('Malformed provider output leaves design intact and re-enables controls');
        await page.evaluate(()=>OhSnapProject.save());
        const saved=await page.evaluate(()=>OhSnapProject.current());
        await page.evaluate(()=>OhSnapProject.load());
        await page.evaluate(()=>enterOfflineProject(OhSnapProject.current(),false));
        assert.equal(await page.evaluate(()=>OhSnapProject.current().user_css),saved.user_css);
        results.push('Native-command save/open round trip retains custom CSS');
        await page.evaluate(()=>OhSnapProject.applyGeneration({overrides:{'--bg-page':'#ab1212'},user_css:'.single-post { padding: 20px; }'}));
        await page.evaluate(()=>OhSnapProject.undo());assert.equal(await page.evaluate(()=>OhSnapProject.current().overrides['--bg-page']),'#17212b');
        await page.evaluate(()=>OhSnapProject.save());await page.evaluate(()=>OhSnapProject.load());await page.evaluate(()=>enterOfflineProject(OhSnapProject.current(),false));
        await page.evaluate(()=>OhSnapProject.redo());assert.equal(await page.evaluate(()=>OhSnapProject.current().overrides['--bg-page']),'#ab1212');
        results.push('Undo/redo and active history position survive save/reopen');
        await page.evaluate(()=>OhSnapProject.updatePreviewContent({site_name:'Montréal — 夜',lead_title:'L’été — 夜 <script>',lead_caption:'A caption & a photograph.'},5));
        await page.waitForFunction(()=>document.querySelector('#preview-frame').contentDocument?.body?.textContent.includes('Montréal — 夜'));
        for(const kind of ['archive','landing','page','post']){
            await page.click(`[data-view="${kind}"]`);await page.waitForTimeout(80);
            assert.ok(await page.evaluate(()=>document.querySelector('#preview-frame').contentDocument.body.textContent.length>50));
        }
        assert.equal(await page.evaluate(()=>document.querySelector('#preview-frame').contentDocument.querySelectorAll('script').length),0);
        results.push('Unicode-safe post/archive/landing/static-page preview');
        for(const width of [1280,768,390]){
            await page.click(`[data-width="${width}"]`);await page.waitForTimeout(300);
            const size=await page.evaluate(()=>{const doc=document.querySelector('#preview-frame').contentDocument;return {width:doc.documentElement.clientWidth,scroll:doc.documentElement.scrollWidth};});
            assert.equal(size.width,width,'Preview must render at the selected real width.');
            assert.ok(size.scroll<=size.width+2,JSON.stringify(size));
            await page.screenshot({path:path.join(out,`preview-${width}.png`)});
        }
        results.push('Desktop/tablet/phone layouts have no horizontal overflow');
        await page.evaluate(()=>{OhSnapProject.updatePreviewContent({site_name:'Stress test'},100);OhSnapPreview.switchView('archive');});
        await page.waitForFunction(()=>document.querySelector('#preview-frame').contentDocument?.querySelectorAll('[data-preview-card]').length===100);
        await page.evaluate(()=>{OhSnapProject.updatePreviewContent({site_name:'Empty test'},0);OhSnapPreview.switchView('post');});
        await page.waitForFunction(()=>document.querySelector('#preview-frame').contentDocument?.body?.textContent.includes('No photographs to show yet.'));
        results.push('100-image and empty-site scenarios render without errors');
        const blocked=await page.evaluate(()=>{
            const checks=[];
            for(const input of [{overrides:{'--made-up':'2px'}},{overrides:{'--grid-gap':'999px'}},{user_css:'body {background:url(//bad.invalid/image)}'},{required_scripts:['asset:public:ss-engine-wall']}]){
                const before=JSON.stringify(OhSnapProject.current());
                try{OhSnapProject.applyGeneration(input);checks.push(false);}catch{checks.push(true);}
            }
            return checks;
        });assert.ok(blocked.every(Boolean));results.push('Unknown variables, invalid ranges, remote CSS and unmounted dependencies are rejected');
        const writes=await page.evaluate(async()=>{
            OhSnapProject.newProject({source:'connected',skin_slug:'test-connected',connected_source:{url:'https://fixture.invalid',oh_snap_ready:true}});
            controlsApplyExternal({'--bg-page':'#123456'});window.__test.confirm=false;let writes=0;
            await OhSnapProject.pushToSite({pushVars:async()=>{writes++;}});window.__test.confirm=true;return writes;
        });assert.equal(writes,0);results.push('Cancelling a variable push sends no site write');
        // SS-2026: a connected site's own stylesheet draws, and only that gets the looser check.
        let turn=0;const connected=async(skin_slug,base_css,user_css='')=>page.evaluate(async args=>{
            const placeholder=document.querySelector('#preview-placeholder');placeholder.classList.remove('hidden');
            document.querySelector('#preview-frame').srcdoc='';window.ohsnapActiveVariables={};
            OhSnapPreview.init(document.querySelector('#preview-frame'),{skin_slug:args.skin_slug,style_css:args.base_css,css_variables:{}});
            OhSnapProject.setContext(args.skin_slug,{source:'connected',mode:'GRAMOFSMACK',base_css:args.base_css,preview_content:{site_name:'Fixture',posts:[{title:'One'}]},connected_source:{url:args.url,skin_slug:args.skin_slug}});
            controlsSetUserCss(args.user_css);
            await new Promise(resolve=>setTimeout(resolve,150));
            const doc=document.querySelector('#preview-frame').contentDocument;
            return {drawn:Boolean(doc?.querySelector('[data-preview-site]')),waiting:!placeholder.classList.contains('hidden'),message:placeholder.textContent.trim(),planted:Boolean(doc?.querySelector('[data-planted]')),errors:OhSnapProject.validateProject().errors};
        },{skin_slug,base_css,user_css,url:`https://fixture-${++turn}.invalid`});
        const skins=path.resolve(root,'../../skins'),undrawn=[];
        for(const slug of fs.readdirSync(skins)){
            const file=path.join(skins,slug,'style.css');if(!fs.existsSync(file))continue;
            const seen=await connected(slug,fs.readFileSync(file,'utf8'));
            if(!seen.drawn||seen.waiting||seen.errors.length)undrawn.push(slug+': '+seen.message+' '+seen.errors.join(' '));
        }
        assert.deepEqual(undrawn,[],'Every real skin must draw when a site is connected.');
        for(const hostile of ['a{} </style><i data-planted></i><style>','a{} /* </style><i data-planted></i> ','@import "https://bad.invalid/a.css";','a{background:url(file:///c:/secret.png)}','a{background:url(java\\73 cript:1)}']){
            const seen=await connected('hostile',hostile);assert.ok(!seen.drawn&&!seen.planted&&seen.errors.length,'Must be refused: '+hostile+' '+JSON.stringify(seen));
            assert.match(seen.message,/can't be drawn/,'A refused preview says so.');
        }
        const closed=await connected('closed','a{} /* </style><i data-planted></i> */ b{}');assert.ok(closed.drawn&&!closed.planted,'A comment cannot plant markup.');
        const typed=await connected('typed','a > b {}','a > b {}');assert.ok(typed.errors.length,'New CSS keeps the strict check.');
        const reopened=await page.evaluate(async()=>{
            controlsSetUserCss('');const url='https://reopen.invalid',make=(css,source='connected')=>({...OhSnapProject.current(),project_id:'reopen-'+source,source,base_css:css,modified:'2999-01-01T00:00:00Z',connected_source:{url}});
            const open=async project=>{window.__test.files['reopen.ohsnap']=JSON.stringify(project);window.__test.openPath='reopen.ohsnap';window.__test.lastAlert='';let loaded=null;try{loaded=await OhSnapProject.load();}catch{}return Boolean(loaded)&&loaded.base_css===project.base_css;};
            return [await open(make('a > b {}')),await open(make('a{}</style><i></i>')),await open(make('a > b {}','offline'))];
        });
        assert.deepEqual(reopened,[true,false,false],'A saved connected project reopens; hostile site CSS and loose offline CSS do not.');
        results.push('Every real skin draws when connected; hostile site CSS and loose new CSS are refused');
        const exports=[];
        assert.deepEqual(await page.locator('#offline-mode option').evaluateAll(options=>options.map(option=>option.value)),['SMACKONEOUT','GRAMOFSMACK','SMACKTALK']);
        assert.match(await page.locator('#offline-mode option[value=GRAMOFSMACK]').textContent(),/SMACKTHEMUP/);
        for(const mode of ['SMACKONEOUT','GRAMOFSMACK','SMACKTALK']){
            await page.evaluate(mode=>{document.querySelector('#offline-mode').value=mode;enterOfflineProject();OhSnapProject.updateMetadata({skin_slug:'test-'+mode.toLowerCase()});},mode);
            if(mode==='SMACKTALK') {
                await page.evaluate(()=>{
                    const control=document.querySelector('#skin-crossover');
                    control.checked=true;
                    control.dispatchEvent(new Event('change'));
                    const theme=document.querySelector('#skin-crossover-theme');
                    theme.value='Alternate Draft';
                    theme.dispatchEvent(new Event('change'));
                });
            }
            await page.evaluate(()=>OhSnapProject.exportPackage());
            const pack=await page.evaluate(()=>window.__test.exports.at(-1));assert.ok(pack);
            const dir=path.join(out,mode);fs.mkdirSync(dir,{recursive:true});for(const file of pack.files)fs.writeFileSync(path.join(dir,file.path),file.content);
            const manifest=JSON.parse(pack.files.find(file=>file.path==='manifest.json').content);assert.equal(manifest.schema_version,2);assert.equal(manifest.templates.default,'layout.php');
            if(mode==='GRAMOFSMACK'){assert.deepEqual(manifest.modes,['carousel','smackthemup']);assert.equal(manifest.features.fedistructure_only,false);}
            exports.push({mode,dir,files:pack.files});
        }
        fs.writeFileSync(path.join(out,'exports.json'),JSON.stringify(exports,null,2));
        const gate=execFileSync('php',[path.join(__dirname,'verify-exports.php'),out],{encoding:'utf8'});console.log(gate.trim());
        results.push('All three normal skin families (including both GRAMOFSMACK and SMACKTHEMUP modes) pass the actual CMS policy and strict renderer');
        assert.deepEqual(errors,[]);
        assert.equal(await page.evaluate(()=>getComputedStyle(document.querySelector('#tab-css')).display),'none');
        fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({passed:results,pageErrors:errors},null,2));
        console.log(JSON.stringify({passed:results,pageErrors:errors},null,2));
    } finally {await browser.close();server.close();}
})().catch(err=>{console.error(err);server.close();process.exitCode=1;});
// ===== SNAPSMACK EOF =====

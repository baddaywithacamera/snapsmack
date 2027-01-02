/** SNAPSMACK_EOF_HEADER: a project keeps its own colours when another skin or site is opened.
 *  Runs the real page, Windows and Linux, against stand-in sites. OHSNAP_WEB picks one folder. */
const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const http=require('node:http');
const path=require('node:path');
const tools=path.resolve(__dirname,'..','..');
const roots=process.env.OHSNAP_WEB ? [path.resolve(process.env.OHSNAP_WEB)]
    : [path.join(tools,'oh-snap','src'),path.join(tools,'linux','oh-snap','web')];
const mime={'.html':'text/html','.js':'text/javascript','.css':'text/css','.png':'image/png'};

async function check(browser,root) {
    const server=http.createServer((req,res)=>{
        const file=path.join(root,path.normalize(decodeURIComponent(new URL(req.url,'http://localhost').pathname)));
        fs.readFile(file,(err,data)=>{if(err){res.writeHead(404).end();return;}res.setHeader('Content-Type',mime[path.extname(file)]||'application/octet-stream');res.end(data);});
    });
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const page=await browser.newPage();
    page.on('dialog',dialog=>dialog.accept());
    await page.goto(`http://127.0.0.1:${server.address().port}/index.html`);
    await page.evaluate(()=>{
        window.site=(name,wait={})=>({
            async skin(slug){ await wait[slug]; return {skin_slug:slug,oh_snap_ready:true,style_css:'',manifest:{name:slug},
                css_variables:window.OH_SNAP_CONTRACT.modes.SMACKONEOUT.variables}; },
        });
        window.enter=(name,wait)=>{ api=window.site(name,wait); activeProfile={url:`https://${name}.test`,key:'k'}; postsData={posts:[]}; };
        window.open_=(slug)=>loadConnectedSkin(slug,{site_name:activeProfile.url});
        window.colour=(value)=>{ controlsApplyExternal({'--bg-page':value}); markDirty(); };
        window.now=()=>{ const p=OhSnapProject.current(); return [p.connected_source?.url,p.skin_slug,p.overrides['--bg-page']]; };
    });
    const A='https://a.test',B='https://b.test';
    const go=code=>page.evaluate(code);

    // Another skin, another site and a new offline project: each time the first keeps its colour.
    await go(async()=>{ enter('a'); await open_('one'); colour('#111111'); await open_('two'); });
    assert.deepEqual(await go(()=>now()),[A,'two',undefined]);
    await go(async()=>{ colour('#222222'); enter('b'); await open_('one'); });
    assert.deepEqual(await go(()=>now()),[B,'one',undefined],'another site was given this site\'s project');
    await go(async()=>{ colour('#333333'); enterOfflineProject(); enter('a'); await open_('one'); });
    assert.deepEqual(await go(()=>now()),[A,'one','#111111']);
    await go(()=>open_('two'));
    assert.deepEqual(await go(()=>now()),[A,'two','#222222']);
    await go(async()=>{ enter('b'); await open_('one'); });
    assert.deepEqual(await go(()=>now()),[B,'one','#333333']);

    // A slow answer: the last skin chosen wins, and a site left behind is not drawn over the next.
    await go(async()=>{ let free; enter('a',{one:new Promise(r=>{free=r;})});
        const slow=open_('one'); await open_('two'); free(); await slow; });
    assert.deepEqual(await go(()=>now()),[A,'two','#222222']);
    await go(async()=>{ let free; enter('a',{two:new Promise(r=>{free=r;})});
        const slow=open_('two'); enter('b'); await open_('one'); free(); await slow; });
    assert.deepEqual(await go(()=>now()),[B,'one','#333333']);

    // An AI answer belongs to the project it was asked about.
    await go(async()=>{ let free; const answer=new Promise(r=>{free=r;});
        OhSnapAI.send=async()=>{ await answer; return {reply:'',summary:'x',overrides:{'--bg-page':'#999999'},user_css:''}; };
        document.querySelector('#ai-input').value='darker';
        const asked=sendAiMessage(); await new Promise(r=>setTimeout(r)); enter('a'); await open_('one'); free(); await asked; });
    assert.deepEqual(await go(()=>now()),[A,'one','#111111']);
    assert.match(await page.locator('#ai-messages').textContent(),/no longer open\. Nothing was changed/);

    await page.close(); server.close();
    console.log(`PASS: OH SNAP projects keep their own colours (${path.relative(tools,root)})`);
}

(async()=>{
    const browser=await chromium.launch({headless:true,channel:process.env.OHSNAP_TEST_BROWSER || 'msedge'});
    try { for(const root of roots) await check(browser,root); } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1);});
// ===== SNAPSMACK EOF =====

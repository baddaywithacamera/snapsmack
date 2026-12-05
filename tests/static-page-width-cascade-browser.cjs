// SNAPSMACK_EOF_HEADER
// SS-1121: the saved Static Page Appearance width and gutter, as the real
// snapsmack_skin_presentation() prints them, measured against each strict
// skin's real stylesheet in Chromium. The block is placed AFTER the skin
// stylesheet, where strict layouts print it.
//   - every skin that only reads the variables gets the owner's values;
//   - RATIONAL GEO, which fixes 1040px on :root, keeps 1040px (PM 13033);
//   - GAME ON and TRUE GRIT reading columns measure 1050px wide;
//   - MUTANT: the same values printed on :root would override RATIONAL GEO,
//     so this test can tell the two apart.
const {chromium}=require('../tools/browser-tests/runtime.cjs');
const fs=require('node:fs');const assert=require('node:assert/strict');const {execFileSync}=require('node:child_process');
const skins=['50-shades-of-noah-grey','chaplin','game-on','glide','impact-printer','new-horizon','rational-geo','scroll','true-grit'];
const php=`define('BASE_URL','/');define('SNAPSMACK_VERSION_SHORT','0.7');require 'core/skin-presentation.php';
$out=[];foreach(json_decode($argv[1],true) as $s){$out[$s]=(string)(snapsmack_skin_presentation(['static_content_width'=>'1050','static_content_gutter'=>'64'],$s)['style']??'');}echo json_encode($out);`;
const styles=JSON.parse(execFileSync('php',['-r',php,JSON.stringify(skins)],{encoding:'utf8'}));
(async()=>{
 const browser=await chromium.launch({headless:true});let checks=0;
 try{
 for(const width of [1920,1440,1024]){
  for(const slug of skins){
   const block=(styles[slug].match(/<style id="snapsmack-layout-vars">[\s\S]*?<\/style>/)||[''])[0];
   assert(block,`${slug}: presentation prints the layout block`);
   const css=fs.readFileSync(`skins/${slug}/style.css`,'utf8');
   const page=await browser.newPage({viewport:{width,height:900}});
   const html=b=>`<style>${css}</style>${b}<div class="static-transmission"><div class="go-static-content">x</div><div class="static-content">x</div></div>`;
   const read=()=>{const r=getComputedStyle(document.documentElement);return{w:r.getPropertyValue('--static-content-width').trim(),g:r.getPropertyValue('--static-content-gutter').trim()};};
   await page.setContent(html(block));const got=await page.evaluate(read);
   if(slug==='rational-geo'){
    assert.equal(got.w,'1040px',`${width} ${slug}: its own fixed 1040px is kept`);
    await page.setContent(html(block.replace('html{',':root{')));
    assert.equal((await page.evaluate(read)).w,'1050px','MUTANT: on :root the owner value would override RATIONAL GEO');
   }else{
    assert.equal(got.w,'1050px',`${width} ${slug}: owner width reaches the page`);
   }
   assert.equal(got.g,'64px',`${width} ${slug}: owner gutter reaches the page`);
   if(slug==='game-on'||slug==='true-grit'){
    await page.setContent(html(block));
    const sel=slug==='game-on'?'.go-static-content':'.static-content';
    const box=await page.evaluate(s=>{const e=document.querySelector(s);e.textContent='x'.repeat(4000);return e.getBoundingClientRect().width;},sel);
    assert(Math.abs(box-Math.min(1050,width))<1,`${width} ${slug}: reading column is ${box}px, expected ${Math.min(1050,width)}`);
    await page.setContent(html(''));
    const before=await page.evaluate(s=>{const e=document.querySelector(s);e.textContent='x'.repeat(4000);return e.getBoundingClientRect().width;},sel);
    assert(Math.abs(before-Math.min(850,width))<1,`${width} ${slug}: without the block it is the skin default 850 (got ${before})`);
   }
   checks++;await page.close();
  }
  console.log(`PASS ${width}px: ${skins.length} skins`);
 }
 }finally{await browser.close();}
 console.log(`${checks} cases passed`);
})().catch(e=>{console.error(e);process.exitCode=1});
// ===== SNAPSMACK EOF =====

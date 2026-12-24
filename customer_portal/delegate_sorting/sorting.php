<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/delegate_sorting.php';
require_once __DIR__ . '/_layout.php';

try {
    $token = (string)($_GET['token'] ?? '');
    $delegate = ds_auth_delegate($db, $token);
    if ($delegate === null) {
        ds_forbidden_and_exit();
    }
    $tq = 'token=' . rawurlencode($token);
    ds_page_start('فرز الأوردات', 'index.php?' . $tq, '', 'sorting', $token);
} catch (Throwable $e) {
    ds_render_fatal_error($e);
}
?>
<div id="sortApp">
<div class="s-card"><div class="s-card-body" style="display:flex;flex-direction:column;gap:12px;max-width:560px;margin:auto">
<video id="scannerVideo" playsinline muted style="width:100%;max-width:100%"></video>
<div style="display:flex;gap:8px"><button id="btnCamStart" type="button" class="s-btn s-btn-green" style="flex:1">تشغيل الكاميرا</button><button id="btnCamStop" type="button" class="s-btn s-btn-muted" style="flex:1">إيقاف</button></div>
<div class="sku-suggest-wrap">
<input id="scanInput" type="text" class="scan-input" placeholder="أدخل SKU..." autocomplete="off" style="font-size:16px" role="combobox" aria-expanded="false" aria-controls="skuSuggest">
<div id="skuSuggest" class="sku-suggest-list" role="listbox" style="display:none"></div>
</div>
<div id="sortMsg" style="display:none"></div>
<div id="results"></div>
</div></div>
<script>
// delegate_sorting.js is loaded with defer, so window.DelegateSorting only
// exists after deferred scripts run, i.e. by DOMContentLoaded. Running this
// inline script immediately left DS undefined and every postJson threw.
document.addEventListener('DOMContentLoaded',function(){
 var DS=window.DelegateSorting,$=function(id){return document.getElementById(id)};
 function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]})}
 function showMsg(t){var e=$('sortMsg');e.textContent=t;e.style.display='flex'}
 function search(){
   var sku=$('scanInput').value.trim(); if(!sku){$('results').innerHTML='';return;}
   DS.postJson('ajax/list_items.php',{q:sku,state:'all'}).then(function(res){
     var items=(res.items||[]).filter(function(i){return String(i.sku||'').toLowerCase()===sku.toLowerCase()||String(i.sku||'').toLowerCase().indexOf(sku.toLowerCase())>-1});
     $('results').innerHTML=items.length?items.map(function(i){
       var sorted=Number(i.is_sorted)===1;
       return '<button type="button" data-line="'+Number(i.id)+'" '+(sorted?'disabled':'')+' style="display:block;width:100%;text-align:right;padding:14px;margin:8px 0;border:1px solid #ddd;border-radius:12px;background:#fff;font-size:16px">'
       +(i.image_url?'<img src="'+esc(i.image_url)+'" alt="" style="width:48px;height:48px;object-fit:cover;vertical-align:middle"> ':'')
       +esc(i.product_name)+' · '+esc(i.order_number)+' · '+esc(i.client_name)+' · '+(sorted?'مفروز':'اضغط للفرز')+'</button>';
     }).join(''):'<p>غير موجود في طلباتك</p>';
   });
 }
 $('results').addEventListener('click',function(e){
   var b=e.target.closest('[data-line]'); if(!b||b.disabled)return; b.disabled=true;
   DS.postJson('ajax/item_sort.php',{ids:[Number(b.dataset.line)],sorted:true}).then(function(res){
     showMsg(res.success?'تم الفرز':'تعذر الفرز'); search();
   });
 });
 var suggestItems=[],suggestIdx=-1;
 function hideSuggest(){$('skuSuggest').style.display='none';$('skuSuggest').innerHTML='';suggestItems=[];suggestIdx=-1;$('scanInput').setAttribute('aria-expanded','false')}
 function pickSuggestion(i){
   var it=suggestItems[i]; if(!it)return; hideSuggest(); $('scanInput').value=it.sku;
   DS.postJson('ajax/find_sku.php',{sku:it.sku}).then(function(res){
     var lines=res.lines||[],orders={}; lines.forEach(function(l){orders[l.order_id]=1});
     if(Object.keys(orders).length<=1&&lines.length===1&&Number(lines[0].is_sorted)!==1){
       DS.postJson('ajax/item_sort.php',{ids:[Number(lines[0].id)],sorted:true}).then(function(r){showMsg(r.success?'تم الفرز':'تعذر الفرز');search()});
     }else{search()}
   });
 }
 function renderSuggest(){
   var box=$('skuSuggest');
   if(!suggestItems.length){
     box.innerHTML='<div class="sku-suggest-empty">لا توجد نتائج مطابقة في طلباتك</div>';
     box.style.display='block';$('scanInput').setAttribute('aria-expanded','true');return;
   }
   box.innerHTML=suggestItems.map(function(i,idx){
     return '<button type="button" role="option" data-suggest="'+idx+'" aria-selected="'+(idx===suggestIdx)+'" class="sku-suggest-item'+(idx===suggestIdx?' is-active':'')+'">'
     +'<span class="sku-suggest-top"><span class="sku-suggest-sku" dir="ltr">'+esc(i.sku)+'</span>'
     +(i.client_name?'<span class="sku-suggest-client">'+esc(i.client_name)+'</span>':'')+'</span>'
     +(i.product_name?'<span class="sku-suggest-name">'+esc(i.product_name)+'</span>':'')
     +'</button>';
   }).join('');
   box.style.display='block';$('scanInput').setAttribute('aria-expanded','true');
   var act=box.querySelector('.sku-suggest-item.is-active');
   if(act&&act.scrollIntoView)act.scrollIntoView({block:'nearest'});
 }
 $('skuSuggest').addEventListener('click',function(e){var b=e.target.closest('[data-suggest]');if(b)pickSuggestion(Number(b.dataset.suggest))});
 $('scanInput').addEventListener('input',function(){
   clearTimeout(window.__t);
   var v=$('scanInput').value.trim();
   if(v.length<3){hideSuggest();return}
   window.__t=setTimeout(function(){
     DS.postJson('ajax/suggest_sku.php',{prefix:v}).then(function(res){suggestItems=res.lines||[];suggestIdx=-1;renderSuggest()}).catch(hideSuggest);
   },250);
 });
 $('scanInput').addEventListener('keydown',function(e){
   if(e.key==='ArrowDown'&&suggestItems.length){e.preventDefault();suggestIdx=Math.min(suggestItems.length-1,suggestIdx+1);renderSuggest()}
   else if(e.key==='ArrowUp'&&suggestItems.length){e.preventDefault();suggestIdx=Math.max(0,suggestIdx-1);renderSuggest()}
   else if(e.key==='Escape'){hideSuggest()}
   else if(e.key==='Enter'){e.preventDefault();if(suggestIdx>=0)pickSuggestion(suggestIdx);else{hideSuggest();search()}}
 });
 var scanner=null,known=[];
 DS.postJson('ajax/list_skus.php',{}).then(function(r){if(r&&r.skus)known=r.skus}).catch(function(){});
 $('btnCamStart').addEventListener('click',function(){
   if(!window.YamanSkuScanner){showMsg('الماسح غير متاح');return}
   if(!scanner)scanner=window.YamanSkuScanner.createScanner({video:$('scannerVideo'),vendorBase:'../../assets/vendor/scanner',getKnownSkus:function(){return known},onState:function(){},onDetected:function(sku){$('scanInput').value=sku;search()}});
   scanner.start().catch(function(){});
 });
 $('btnCamStop').addEventListener('click',function(){if(scanner)scanner.stop()});
});
</script>
<?php ds_page_end(); ?>

(function(){
  'use strict';

  function openCloseHandlers(e){
    var open=e.target.closest('[data-fcpf-size-guide-open]');
    if(open){
      var dialog=document.getElementById(open.getAttribute('data-fcpf-size-guide-open'));
      if(dialog && typeof dialog.showModal==='function'){ dialog.showModal(); }
      return;
    }
    var close=e.target.closest('[data-fcpf-size-guide-close]');
    if(close){ var d=close.closest('dialog'); if(d) d.close(); }
  }
  document.addEventListener('click', openCloseHandlers);
  document.addEventListener('click', function(e){
    if(e.target && e.target.matches('dialog.fcpf-size-guide-dialog')){
      var r=e.target.getBoundingClientRect();
      if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)e.target.close();
    }
  });

  function normalizeLabel(value){
    return String(value||'').replace(/\s+/g,' ').trim().toLowerCase();
  }
  function findSizeSelector(root){
    if(!root) return null;
    var selectors=root.querySelectorAll('.fct-attribute-selector');
    for(var i=0;i<selectors.length;i++){
      var label=selectors[i].querySelector('.fct-attribute-label');
      if(label && normalizeLabel(label.textContent)==='size') return selectors[i];
    }
    return null;
  }
  function placeGuideNearSize(root, node){
    if(!root || !node) return false;
    var sizeSelector=findSizeSelector(root);
    if(sizeSelector && sizeSelector.parentNode){
      sizeSelector.parentNode.insertBefore(node,sizeSelector.nextSibling);
      return true;
    }
    return false;
  }
  function placeStaticGuides(){
    document.querySelectorAll('.fcpf-size-guide-entry:not([data-fcpf-positioned])').forEach(function(entry){
      if(entry.closest('[data-fcpf-quick-view-guide]')) return;
      var embedded=entry.closest('[data-fcpf-embedded-product]');
      var section=entry.closest('[data-fluent-cart-product-pricing-section]') || (embedded ? embedded.querySelector('[data-fluent-cart-product-pricing-section]') : document.querySelector('[data-fluent-cart-product-pricing-section]'));
      if(embedded && section && !findSizeSelector(section)){
        var anchor=section.querySelector('[data-fluent-cart-product-quantity-container],.fct-product-buttons-wrap');
        if(anchor && anchor.parentNode){anchor.parentNode.insertBefore(entry,anchor);entry.setAttribute('data-fcpf-positioned','1');return;}
      }
      if(section && placeGuideNearSize(section,entry)) entry.setAttribute('data-fcpf-positioned','1');
    });
  }

  var requestToken=0;
  function productIdFromModal(modal){
    if(!modal) return 0;
    var own=modal.getAttribute('data-product-id');
    if(own && /^\d+$/.test(own)) return parseInt(own,10);
    var node=modal.querySelector('[data-product-id]');
    var value=node ? node.getAttribute('data-product-id') : '';
    return value && /^\d+$/.test(value) ? parseInt(value,10) : 0;
  }
  function clearBridge(modal){
    if(!modal) return;
    modal.querySelectorAll('[data-fcpf-quick-view-guide]').forEach(function(node){node.remove();});
    delete modal.dataset.fcpfSizeGuideLoaded;
  }
  function scanQuickView(){
    var modal=document.querySelector('[data-fluent-cart-shop-app-single-product-modal]');
    if(!modal) return;
    var productId=productIdFromModal(modal);
    if(!productId) return;
    if(modal.dataset.fcpfSizeGuideLoaded===String(productId)) return;
    clearBridge(modal);
    modal.dataset.fcpfSizeGuideLoaded=String(productId);
    var config=window.FCPFSizeGuide||{};
    if(!config.restBase) return;
    var token=++requestToken;
    fetch(config.restBase+encodeURIComponent(productId),{credentials:'same-origin',headers:{'Accept':'application/json'}})
      .then(function(response){ if(!response.ok) return null; return response.json(); })
      .then(function(data){
        if(token!==requestToken || !data || !data.html || !document.contains(modal)) return;
        if(productIdFromModal(modal)!==productId) return;
        var wrap=document.createElement('div');
        wrap.setAttribute('data-fcpf-quick-view-guide','1');
        wrap.innerHTML=data.html;
        if(!placeGuideNearSize(modal,wrap)){
          var quantity=modal.querySelector('[data-fluent-cart-product-quantity-container]');
          var buttons=modal.querySelector('.fct-product-buttons-wrap,[data-fluent-cart-add-to-cart-button]');
          var anchor=quantity || (buttons ? buttons.closest('.fct-product-buttons-wrap') || buttons : null);
          if(anchor && anchor.parentNode) anchor.parentNode.insertBefore(wrap,anchor);
          else modal.appendChild(wrap);
        }
      })
      .catch(function(){ /* A missing/unavailable guide must never affect the product modal. */ });
  }
  var queued=false;
  function queueScan(){
    if(queued) return;
    queued=true;
    requestAnimationFrame(function(){ queued=false; placeStaticGuides(); scanQuickView(); });
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',queueScan); else queueScan();
  new MutationObserver(queueScan).observe(document.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['data-product-id']});
})();

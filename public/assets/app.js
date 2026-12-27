(function(){
  var saved = localStorage.getItem('mikhmon-theme');
  if (saved) document.documentElement.setAttribute('data-theme', saved);
  var MOON = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
  var SUN = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>';
  document.addEventListener('DOMContentLoaded', function(){
    // Tautan verifikasi dan reset menaruh token pada fragment URL agar
    // tidak tercatat pada access log server. Pindahkan ke formulir lalu
    // hapus dari bilah alamat supaya tidak ikut tersalin atau terlihat.
    if (window.location.hash.indexOf('#token=') === 0) {
      var token = decodeURIComponent(window.location.hash.slice(7));
      var tokenInput = document.querySelector('input[name="token"]');
      if (tokenInput && /^[a-f0-9]{64}$/.test(token)) tokenInput.value = token;
      if (window.history && window.history.replaceState) {
        window.history.replaceState(null, document.title,
          window.location.pathname + window.location.search);
      }
    }
    var b = document.createElement('button');
    b.id = 'theme-toggle'; b.type = 'button';
    function render(){
      var dark = document.documentElement.getAttribute('data-theme') === 'dark';
      b.innerHTML = dark ? SUN : MOON;
      b.title = dark ? 'Tema terang' : 'Tema gelap';
      b.setAttribute('aria-label', b.title);
    }
    render();
    b.addEventListener('click', function(){
      var next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      localStorage.setItem('mikhmon-theme', next);
      render();
    });
    var topbar=document.querySelector('.topbar'); if(topbar){var logout=topbar.querySelector('.logout-form'); topbar.insertBefore(b,logout||null);}else{document.body.appendChild(b);}
    document.querySelectorAll('form').forEach(function(form){
      form.addEventListener('submit', function(){
        var submitter=document.activeElement;
        if(!submitter || submitter.tagName!=='BUTTON') submitter=form.querySelector('button[type="submit"],button:not([type])');
        if(submitter && !submitter.disabled){
          submitter.setAttribute('aria-busy','true');
          submitter.dataset.label=submitter.textContent;
          submitter.textContent='Memproses';
          setTimeout(function(){submitter.disabled=true;},0);
        }
      });
    });
    var printButton = document.getElementById('print-vouchers');
    if (printButton) printButton.addEventListener('click', function(){ window.print(); });
  });
})();

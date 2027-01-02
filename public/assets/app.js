(function(){
  var saved = null; try { saved = localStorage.getItem('mikhmon-theme'); } catch (e) {}
  if (saved) document.documentElement.setAttribute('data-theme', saved);
  var MOON = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
  var SUN = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>';
  document.addEventListener('DOMContentLoaded', function(){
    // Tautan verifikasi dan reset menaruh token pada fragment URL agar
    // tidak tercatat pada access log server. Pindahkan ke formulir lalu
    // hapus dari bilah alamat supaya tidak ikut tersalin atau terlihat.
    if (window.location.hash.indexOf('#token=') === 0) {
      var token = '';
      try { token = decodeURIComponent(window.location.hash.slice(7)); } catch (e) { token = ''; }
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
      try { localStorage.setItem('mikhmon-theme', next); } catch (e) {}
      render();
    });
    var topbar=document.querySelector('.topbar'); if(topbar){var logout=topbar.querySelector('.logout-form'); topbar.insertBefore(b,logout||null);}else{document.body.appendChild(b);}
    document.querySelectorAll('form').forEach(function(form){
      form.addEventListener('submit', function(event){
        var submitter = event.submitter || document.activeElement;
        var confirmMsg = (submitter && submitter.getAttribute && submitter.getAttribute('data-confirm'))
          || form.getAttribute('data-confirm');
        if (confirmMsg && !window.confirm(confirmMsg)) {
          event.preventDefault();
          event.stopImmediatePropagation();
          return;
        }
        if (event.defaultPrevented || form.hasAttribute('data-download')) return;
        if(!submitter || submitter.tagName!=='BUTTON') submitter=form.querySelector('button[type="submit"],button:not([type])');
        if(submitter && !submitter.disabled){
          submitter.setAttribute('aria-busy','true');
          submitter.dataset.label=submitter.textContent;
          submitter.textContent='Memproses';
          setTimeout(function(){submitter.disabled=true;},0);
        }
      });
    });
    window.addEventListener('pageshow', function(){
      document.querySelectorAll('button[disabled][data-label]').forEach(function(btn){
        btn.disabled = false; btn.textContent = btn.dataset.label; btn.removeAttribute('aria-busy');
      });
    });
    var printButton = document.getElementById('print-vouchers');
    if (printButton) printButton.addEventListener('click', function(){ window.print(); });
  });
})();

/* Motion mewah v0.14.0: hitung angka sekali, reveal landing,
   progress navigasi. Reduced motion dan tanpa JavaScript tetap aman. */
(function(){
  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!reduced) document.documentElement.classList.add('js-motion');
  document.addEventListener('DOMContentLoaded', function(){
    var progress = document.createElement('div');
    progress.id = 'nav-progress';
    progress.setAttribute('aria-hidden', 'true');
    document.body.appendChild(progress);
    function startProgress(){
      if (reduced) return;
      progress.classList.remove('is-done');
      progress.classList.add('is-active');
      var main = document.querySelector('.main, .wrap');
      if (main) main.classList.add('is-navigating');
    }
    window.addEventListener('pageshow', function(){
      progress.classList.remove('is-active');
      progress.classList.add('is-done');
      var main = document.querySelector('.main, .wrap');
      if (main) main.classList.remove('is-navigating');
    });
    document.querySelectorAll('a[href]').forEach(function(link){
      link.addEventListener('click', function(event){
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (link.target && link.target !== '_self') return;
        if (link.hasAttribute('download')) return;
        var href = link.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#' || href.indexOf('mailto:') === 0 || href.indexOf('tel:') === 0) return;
        var url;
        try { url = new URL(link.href, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin) return;
        if (url.pathname === window.location.pathname && url.search === window.location.search) return;
        startProgress();
      });
    });
    document.querySelectorAll('form').forEach(function(form){
      form.addEventListener('submit', function(event){
        if (event.defaultPrevented || form.hasAttribute('data-download')) return;
        startProgress();
      });
    });

    if (reduced) return;

    /* Angka dashboard dan ringkasan bergulir tenang sekali,
       nilai akhir persis teks aslinya. */
    function formatId(value){ return value.toLocaleString('id-ID'); }
    document.querySelectorAll('.stat .num, .summary-num').forEach(function(el){
      var original = (el.textContent || '').trim();
      var match = original.match(/^(Rp\s*)?([0-9][0-9.]*)$/);
      if (!match) return;
      var target = parseInt(match[2].replace(/\./g, ''), 10);
      if (!isFinite(target) || target <= 0) return;
      var prefix = match[1] ? 'Rp' : '';
      var started = null;
      var duration = 650;
      function frame(now){
        if (!started) started = now;
        var t = Math.min(1, (now - started) / duration);
        var eased = 1 - Math.pow(1 - t, 3);
        el.textContent = prefix + formatId(Math.round(target * eased));
        if (t < 1) window.requestAnimationFrame(frame);
        else el.textContent = original;
      }
      window.requestAnimationFrame(frame);
    });

    /* Reveal landing sekali saat masuk layar. Kelas dipasang dari
       JavaScript, jadi tanpa JavaScript isi tetap terlihat. */
    var revealItems = document.querySelectorAll(
      '.landing-section .section-head, .work-grid article, .start-steps li, .price-card, .landing-close'
    );
    if ('IntersectionObserver' in window && revealItems.length) {
      var observer = new IntersectionObserver(function(entries){
        entries.forEach(function(entry){
          if (entry.isIntersecting) {
            entry.target.classList.add('is-visible');
            observer.unobserve(entry.target);
          }
        });
      }, {threshold: 0.12, rootMargin: '0px 0px -6% 0px'});
      revealItems.forEach(function(el, index){
        el.classList.add('reveal');
        el.style.transitionDelay = Math.min(index % 4, 3) * 55 + 'ms';
        observer.observe(el);
      });
    }
  });
})();

{{-- A message left by a redirect (session flash 'error' or 'success'): signing in or out. Shown over the
     page for a few seconds; click to dismiss. --}}
@php($flash = session('error') ? ['error', session('error')] : (session('success') ? ['success', session('success')] : null))
@if ($flash)
    <div id="oz-flash" role="{{ $flash[0] === 'error' ? 'alert' : 'status' }}"
         style="position:fixed;top:16px;left:50%;transform:translateX(-50%);z-index:10000;max-width:min(560px,calc(100vw - 32px));padding:12px 18px;border-radius:10px;font:500 15px/1.4 'Instrument Sans',ui-sans-serif,system-ui,sans-serif;box-shadow:0 8px 28px rgba(0,0,0,.28);cursor:pointer;color:#fff;background:{{ $flash[0] === 'error' ? '#B3261E' : '#0a6cb8' }}">
        {{ $flash[1] }}
    </div>
    <script>
        (() => {
            const flash = document.getElementById('oz-flash');
            const close = () => flash.remove();
            flash.addEventListener('click', close);
            setTimeout(close, {{ $flash[0] === 'error' ? 8000 : 4000 }});
        })();
    </script>
@endif

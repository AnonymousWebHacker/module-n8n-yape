<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="color-scheme" content="light">
    @php($pageHeading = $checkout->payment_id ? 'Pagado con Yape' : ($settled ? 'Factura pagada' : 'Pagar con Yape'))
    <title>{{ $pageHeading }} · {{ $invoiceNumber }}</title>
    <style>
        :root { color-scheme: light; --ink: #271035; --muted: #655b70; --violet: #762194; --border: #e5dced; --soft: #f6effa; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: linear-gradient(145deg, #faf6fc, #f4eef8); color: var(--ink); font: 1rem/1.55 system-ui, sans-serif; }
        [hidden] { display: none !important; }
        header { background: #fff; border-bottom: 1px solid var(--border); }
        .header-inner, main { width: min(100% - 2rem, 55rem); margin-inline: auto; }
        .header-inner { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .7rem 1rem; min-height: 4.5rem; padding-block: .7rem; }
        .merchant { display: flex; align-items: center; flex-wrap: wrap; gap: .8rem; font-weight: 750; overflow-wrap: anywhere; }
        .merchant img { width: auto; height: auto; max-width: min(9rem, 55vw); max-height: 2.5rem; object-fit: contain; }
        .badge { padding: .25rem .65rem; border-radius: 999px; background: var(--soft); color: #662078; font-size: .78rem; font-weight: 700; }
        main { padding-block: clamp(1.6rem, 5vw, 4rem); }
        .title { display: flex; align-items: center; gap: .75rem; margin-bottom: 1.15rem; }
        .title img { width: clamp(2.4rem, 7vw, 3rem); height: auto; }
        h1, h2, p { margin: 0; }
        h1 { font-size: clamp(1.7rem, 5vw, 2.65rem); letter-spacing: -.045em; line-height: 1.12; }
        h2 { font-size: 1.25rem; letter-spacing: -.025em; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 1.35rem; box-shadow: 0 12px 32px #360e4b0e; }
        .checkout { display: grid; grid-template-columns: 1fr 1fr; }
        .section { min-width: 0; padding: clamp(1.15rem, 4vw, 2.4rem); }
        .summary, .feedback { text-align: center; }
        .form-panel { display: grid; align-content: center; border-inline-start: 1px solid var(--border); }
        .amount { display: block; margin-top: .2rem; font-size: clamp(1.65rem, 4vw, 2.15rem); font-weight: 750; letter-spacing: -.035em; line-height: 1.15; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        figure { margin: 1.15rem auto .65rem; }
        figure img { display: block; width: min(15rem, 100%); height: auto; margin: auto; padding: .45rem; border: 1px solid var(--border); border-radius: .8rem; }
        figcaption, .hint { color: var(--muted); font-size: .88rem; }
        figcaption { margin-top: .45rem; font-weight: 650; }
        .hint { margin-top: .45rem; }
        label { display: block; font-size: 1.25rem; font-weight: 750; letter-spacing: -.025em; }
        input, button { font: inherit; }
        input { display: block; width: 100%; min-height: 3.55rem; border: 1px solid #9b82a8; border-radius: .8rem; margin: .8rem 0 .9rem; color: var(--ink); text-align: center; font-size: 1.55rem; font-weight: 750; letter-spacing: .45em; padding-inline-start: .45em; }
        button, .back { min-height: 2.8rem; border: 0; border-radius: .75rem; font-weight: 750; }
        button { width: 100%; padding: .65rem 1rem; background: var(--violet); color: white; cursor: pointer; }
        button:disabled { opacity: .65; cursor: wait; }
        :focus-visible { outline: 3px solid #9b43bc; outline-offset: 3px; }
        .feedback { padding: clamp(1.5rem, 5vw, 2.8rem); }
        .feedback .hint { margin-bottom: .85rem; }
        .status-icon { display: grid; place-items: center; width: 3rem; height: 3rem; margin: 0 auto .75rem; border-radius: 50%; background: #e1f5e8; color: #17643c; font-size: 1.45rem; font-weight: 850; }
        .pending .status-icon { background: transparent; border: .3rem solid #eadcf2; border-top-color: var(--violet); animation: spin 900ms linear infinite; }
        [role=status] { margin-top: .8rem; color: #623575; font-size: .9rem; }
        .back { display: inline-flex; align-items: center; margin-top: 1.1rem; padding: .6rem 1rem; background: var(--soft); color: #652079; }
        .celebration { position: relative; width: 5rem; margin: 0 auto .9rem; }
        .celebration .status-icon { position: relative; width: 3.6rem; height: 3.6rem; margin: 0 auto; font-size: 1.85rem; }
        .celebration i { position: absolute; inset: 50%; width: .45rem; height: .45rem; border-radius: .12rem; background: var(--violet); opacity: 0; }
        .celebration i:nth-child(1) { --x: -2.8rem; --y: -1.35rem; }
        .celebration i:nth-child(2) { --x: 2.45rem; --y: -2rem; background: #d69219; }
        .celebration i:nth-child(3) { --x: 2.8rem; --y: .7rem; background: #1a8a59; }
        .celebration i:nth-child(4) { --x: -2rem; --y: 1.4rem; background: #d69219; }
        @media (prefers-reduced-motion: no-preference) {
            #confirmed:not([hidden]) .status-icon { animation: pop .55s cubic-bezier(.2,.85,.35,1.3) both; }
            #confirmed:not([hidden]) .celebration i { animation: confetti .8s ease-out both; }
        }
        @keyframes pop { from { transform: scale(.55); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        @keyframes confetti {
            20% { opacity: 1; }
            75% { opacity: .9; }
            to { opacity: 0; transform: translate(var(--x), var(--y)) rotate(140deg); }
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (max-width: 40rem) {
            .checkout { grid-template-columns: 1fr; }
            .form-panel { border-inline-start: 0; border-top: 1px solid var(--border); }
        }
        @media (prefers-reduced-motion: reduce) { .pending .status-icon { animation: none; } }
    </style>
</head>
<body>
<header>
    <div class="header-inner">
        <div class="merchant">
            @if ($companyLogo)
                <img src="{{ $companyLogo }}" alt="">
            @endif
            <span>{{ $companyName }}</span>
        </div>
        <span class="badge">Simulación</span>
    </div>
</header>
<main>
    <div class="title">
        <img src="{{ route('pgm.yape.logo') }}" alt="">
        <h1 id="checkout-heading">{{ $pageHeading }}</h1>
    </div>

    @if (! $checkout->payment_id && ! $settled)
        <div class="card checkout">
            <section class="section summary">
                <h2>Factura {{ $invoiceNumber }}</h2>
                <strong class="amount">S/ {{ $amount }}</strong>
                <figure>
                    <img src="{{ $qr }}" width="240" height="240" alt="{{ $hasCompanyQr ? 'QR de Yape de la empresa' : 'QR ilustrativo' }}">
                    <figcaption>{{ $hasCompanyQr ? 'QR de Yape de la empresa' : 'QR ilustrativo' }}</figcaption>
                    @if ($hasCompanyQr)
                        <p class="hint">Modo de simulación. No hagas una transferencia real durante la prueba.</p>
                    @endif
                </figure>
            </section>
            <form class="section form-panel" method="post" action="{{ route('pgm.yape.demo.confirm', ['token' => $checkout->token]) }}">
                @csrf
                <label for="code">Confirma tu pago</label>
                <p class="hint" id="code-hint">Ingresa el código de tres dígitos del aviso simulado.</p>
                <input id="code" name="code" inputmode="numeric" autocomplete="off" maxlength="3" pattern="[0-9]{3}" placeholder="•••" aria-describedby="code-hint" required>
                <button type="submit">Comprobar pago</button>
                <p role="status" hidden></p>
            </form>
        </div>
        <section class="card feedback pending" id="checking" aria-live="polite" hidden>
            <span class="status-icon" aria-hidden="true"></span>
            <h2>Comprobando tu pago</h2>
            <p class="hint">No vuelvas a pagar.</p>
        </section>
    @endif

    <section class="card feedback" id="confirmed" aria-live="polite" @if (! $checkout->payment_id && ! $settled) hidden @endif>
        <div class="celebration" aria-hidden="true">
            <i></i><i></i><i></i><i></i>
            <span class="status-icon">✓</span>
        </div>
        <h2>{{ $settled && ! $checkout->payment_id ? 'Factura pagada' : 'Pago simulado confirmado' }}</h2>
        <p class="hint">Factura {{ $invoiceNumber }}</p>
        <strong class="amount">S/ {{ $amount }}</strong>
        <div id="receipt-options" @unless ($receiptUrl) hidden @endunless>
            <p class="hint">Puedes descargar tu recibo de pago o cerrar esta ventana.</p>
            <a class="back" id="receipt" @if ($receiptUrl) href="{{ $receiptUrl }}" @endif download>Descargar recibo de pago (PDF)</a>
        </div>
    </section>
</main>
<script>
    const form = document.querySelector('form');
    const checkout = document.querySelector('.checkout');
    const checking = document.querySelector('#checking');
    const confirmed = document.querySelector('#confirmed');
    const status = form?.querySelector('[role=status]');
    const receipt = document.querySelector('#receipt');
    const receiptOptions = document.querySelector('#receipt-options');

    function showError(message) {
        checkout.hidden = false;
        checking.hidden = true;
        status.textContent = message;
        status.hidden = false;
        form.querySelector('button').disabled = false;
        form.querySelector('input').focus();
    }

    form?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button');
        const data = new FormData(form);
        button.disabled = true;
        status.hidden = true;
        checkout.hidden = true;
        checking.hidden = false;

        for (let attempt = 0; attempt < 12; attempt++) {
            try {
                const response = await fetch(form.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (result.status === 'confirmed') {
                    if (result.receipt_url) {
                        receipt.href = result.receipt_url;
                        receiptOptions.hidden = false;
                    }
                    checking.hidden = true;
                    confirmed.hidden = false;
                    document.querySelector('#checkout-heading').textContent = 'Pagado con Yape';
                    document.title = 'Pagado con Yape · ' + @json($invoiceNumber);
                    return;
                }
                if (result.status === 'review') {
                    showError('El aviso requiere revisión.');
                    return;
                }
                if (attempt < 11) await new Promise(resolve => setTimeout(resolve, 11000));
            } catch {
                showError('No pudimos verificar el aviso. Vuelve a intentarlo con el mismo código.');
                return;
            }
        }
        showError('El aviso sigue pendiente. Puedes volver a comprobarlo con el mismo código.');
    });
</script>
</body>
</html>

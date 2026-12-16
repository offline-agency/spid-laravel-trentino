<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Simulatore locale SPID (AAC Trentino)</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; background: #f2f4f7; color: #1c2024; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 760px; margin: 2rem auto; padding: 0 1rem; }
        .banner { background: #fff4d6; border: 2px solid #c98a00; border-radius: 6px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; }
        .banner strong { display: block; font-size: 1.15rem; margin-bottom: .25rem; }
        .card { background: #fff; border: 1px solid #d5dbe1; border-radius: 6px; padding: 1.25rem; margin-bottom: 1.25rem; }
        h1 { font-size: 1.5rem; margin: 0 0 1rem; }
        h2 { font-size: 1.15rem; margin: 0 0 .75rem; }
        .errors { background: #fdecec; border: 1px solid #d64545; border-radius: 6px; padding: .75rem 1.25rem; margin-bottom: 1.25rem; }
        .user { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: .6rem 0; border-bottom: 1px solid #e6e9ed; }
        .user:last-child { border-bottom: 0; }
        .muted { color: #5c6670; font-size: .875rem; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem 1rem; margin-bottom: 1rem; }
        label { display: block; font-weight: 600; font-size: .875rem; margin-bottom: .25rem; }
        input[type=text], input[type=email] { width: 100%; padding: .45rem .6rem; border: 1px solid #b8c1ca; border-radius: 4px; font: inherit; }
        button { cursor: pointer; border-radius: 4px; padding: .45rem .9rem; font: inherit; font-weight: 600; border: 1px solid #0066cc; background: #0066cc; color: #fff; }
        button.deny { background: #fff; color: #b32121; border-color: #b32121; }
        @media (max-width: 560px) { .grid { grid-template-columns: 1fr; } .user { flex-direction: column; align-items: flex-start; } }
    </style>
</head>
<body>
<main>
    <div class="banner" role="alert">
        <strong>Simulatore locale SPID</strong>
        Questa pagina sostituisce AAC Trentino solo in sviluppo: nessun identity provider reale viene contattato.
        Scegli un'identità sintetica, oppure nega il consenso per provare il percorso di errore.
    </div>

    <h1>Accesso con SPID (simulato)</h1>

    @if (isset($errors) && $errors->any())
        <div class="errors" role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="card">
        <h2>Utenti esistenti</h2>
        @forelse ($users as $user)
            <form method="POST" action="{{ route('spid.local-aac.respond') }}" class="user">
                @csrf
                <input type="hidden" name="state" value="{{ $state }}">
                <input type="hidden" name="decision" value="grant">
                <input type="hidden" name="fiscal_code" value="{{ $user['fiscal_code'] }}">
                <input type="hidden" name="name" value="{{ $user['name'] }}">
                <input type="hidden" name="surname" value="{{ $user['surname'] }}">
                <input type="hidden" name="email" value="{{ $user['email'] }}">
                <span>
                    {{ $user['name'] }} {{ $user['surname'] }}<br>
                    <span class="muted">
                        {{ $user['fiscal_code'] }}
                        @if ($user['roles'] !== null)
                            · {{ $user['roles'] !== '' ? $user['roles'] : 'nessun ruolo' }}
                        @endif
                    </span>
                </span>
                <button type="submit">Accedi come</button>
            </form>
        @empty
            <p class="muted">Nessun utente con codice fiscale nel database.</p>
        @endforelse
    </section>

    <section class="card">
        <h2>Nuova identità</h2>
        <form method="POST" action="{{ route('spid.local-aac.respond') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $state }}">
            <input type="hidden" name="decision" value="grant">
            <div class="grid">
                <div>
                    <label for="fiscal_code">Codice fiscale</label>
                    <input id="fiscal_code" name="fiscal_code" type="text" value="RSSMRA80A01H501U" minlength="16" maxlength="16" required>
                </div>
                <div>
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="mario.rossi@example.test">
                </div>
                <div>
                    <label for="name">Nome</label>
                    <input id="name" name="name" type="text" value="Mario" required>
                </div>
                <div>
                    <label for="surname">Cognome</label>
                    <input id="surname" name="surname" type="text" value="Rossi">
                </div>
            </div>
            <button type="submit">Accedi con questa identità</button>
        </form>
    </section>

    <section class="card">
        <h2>Consenso</h2>
        <form method="POST" action="{{ route('spid.local-aac.respond') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $state }}">
            <input type="hidden" name="decision" value="deny">
            <button type="submit" class="deny">Nega il consenso</button>
        </form>
    </section>
</main>
</body>
</html>

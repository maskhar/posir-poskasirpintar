<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset password — POSIR - POS Kasir Pintar</title>
    <style>body{font-family:system-ui,sans-serif;background:#f4f7f6;color:#19332e;margin:0;min-height:100vh;display:grid;place-items:center}main{background:white;max-width:420px;width:calc(100% - 3rem);padding:2rem;border-radius:16px;box-shadow:0 6px 30px #19332e14}label{display:block;margin-top:1rem;font-weight:600}input{box-sizing:border-box;width:100%;padding:.75rem;margin-top:.35rem;border:1px solid #b8c8c3;border-radius:8px;font:inherit}button{width:100%;padding:.85rem;margin-top:1.5rem;border:0;border-radius:8px;background:#126853;color:white;font:inherit;cursor:pointer}.error{color:#a32222}</style>
</head>
<body>
<main>
    <h1>Atur ulang password</h1>
    <p>Masukkan password baru untuk akun POSIR.</p>
    @if ($errors->any()) <p class="error" role="alert">{{ $errors->first() }}</p> @endif
    <form method="post" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $email }}">
        <label for="password">Password baru</label>
        <input id="password" name="password" type="password" minlength="12" required autocomplete="new-password">
        <label for="password_confirmation">Ulangi password baru</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" required autocomplete="new-password">
        <button type="submit">Simpan password</button>
    </form>
</main>
</body>
</html>

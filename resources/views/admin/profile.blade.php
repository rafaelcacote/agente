@extends('admin.layout')

@section('title', 'Perfil')

@section('content')
<div class="page-header">
    <h2>Perfil</h2>
</div>

<div class="card">
    <h3>Seus dados</h3>
    <div class="form-group">
        <label>Nome</label>
        <input type="text" value="{{ $user->name }}" readonly>
    </div>
    <div class="form-group">
        <label>E-mail</label>
        <input type="email" value="{{ $user->email }}" readonly>
    </div>
</div>

<div class="card">
    <h3>Alterar senha</h3>
    <p class="hint" style="margin-bottom:1rem">Preencha apenas se quiser trocar a senha.</p>
    <form method="POST" action="{{ route('admin.profile.password') }}" autocomplete="off">
        @csrf
        @method('PUT')
        <div class="form-group">
            <label for="current_password">Senha atual</label>
            <input type="password" id="current_password" name="current_password" autocomplete="current-password">
            @error('current_password')<div class="error">{{ $message }}</div>@enderror
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="password">Nova senha</label>
                <input type="password" id="password" name="password" autocomplete="new-password">
                @error('password')<div class="error">{{ $message }}</div>@enderror
            </div>
            <div class="form-group">
                <label for="password_confirmation">Confirmar nova senha</label>
                <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Salvar senha</button>
    </form>
</div>
@endsection

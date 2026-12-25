@extends('admin.layout')

@section('title', 'Evidencia de resultado incoherente')

@section('content')
    <h1 class="h3 mb-3">No se puede mostrar esta pantalla</h1>
    <div class="alert alert-danger" role="alert">{{ $message }}</div>
    <p>La pantalla requiere una revisión técnica de la evidencia antes de continuar. No se ha reparado ni modificado ningún resultado.</p>
    <a href="{{ route('admin.dashboard') }}" class="btn btn-outline-secondary">Volver al panel</a>
@endsection

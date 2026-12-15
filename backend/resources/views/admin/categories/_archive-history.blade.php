<div class="col-12">
    <div class="card page-card">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <h2 class="h4">Archivo administrativo</h2>
                <a class="btn btn-outline-primary" href="{{ route('admin.categories.archive.preview', [$category, $category->archived_at ? 'reactivated' : 'archived']) }}">
                    {{ $category->archived_at ? 'Previsualizar reactivación' : 'Previsualizar archivo' }}
                </a>
            </div>
            @if ($archiveEvents->isNotEmpty())
                <div class="table-responsive mt-3">
                    <table class="table mb-0">
                        <thead>
                            <tr><th>Acción</th><th>Fecha (UTC)</th><th>Administrador</th><th>Motivo</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($archiveEvents->reverse() as $event)
                                <tr>
                                    <td>{{ $event->action === 'archived' ? 'Archivo' : 'Reactivación' }}</td>
                                    <td>{{ $event->recorded_at }}</td>
                                    <td>{{ $event->actor_name_snapshot }}</td>
                                    <td>{{ $event->reason }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>

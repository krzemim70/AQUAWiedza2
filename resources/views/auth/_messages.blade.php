@if (session('status'))
    <x-alert type="success" role="status">{{ session('status') }}</x-alert>
@endif
@if ($errors->any())
    <x-alert type="error" role="alert">
        <ul class="m-0 list-disc pl-6">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </x-alert>
@endif

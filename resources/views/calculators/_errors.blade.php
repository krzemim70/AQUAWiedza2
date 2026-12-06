@if ($errors->any())
    <x-alert type="error" role="alert" tabindex="-1">
        <div>
            <p class="font-semibold">Popraw dane w formularzu:</p>
            <ul class="m-0 list-disc pl-6">
                @foreach ($errors->keys() as $key)
                    <li><a href="#c-{{ str_replace('.', '-', $key) }}">{{ $errors->first($key) }}</a></li>
                @endforeach
            </ul>
        </div>
    </x-alert>
@endif

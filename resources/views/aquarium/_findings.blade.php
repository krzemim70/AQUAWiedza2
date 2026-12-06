{{-- Lista ustaleń zgodności z dowodem. Zmienna: $findings (list<Finding>). Ważność podana tekstem, nie samym kolorem. --}}
<ul class="m-0 list-none divide-y divide-line border-t border-line p-0">
    @foreach ($findings as $finding)
        <li class="py-3">
            <p class="m-0"><strong class="font-semibold">{{ $finding->severity->label() }}.</strong> {{ $finding->text }}</p>
            <x-why :evidence="$finding->evidence" />
        </li>
    @endforeach
</ul>

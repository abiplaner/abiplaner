<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Version</h2>
    </x-slot>

    <div class="py-10">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <p class="text-sm text-gray-600">Installiert</p>
                <p class="text-2xl font-bold text-gray-900">{{ $installiert }}</p>

                @if ($neuere !== null)
                    <div class="mt-4 rounded-lg border border-blue-200 bg-blue-50 p-4 text-blue-900">
                        <p class="font-semibold">Version {{ $neuere }} ist da.</p>
                        @include('admin.version-teile.anleitung', ['neuerungen' => $stand['neuerungen']])
                    </div>
                @elseif ($stand['version'] !== null)
                    <p class="mt-2 text-sm text-green-700">✓ Bei der letzten erfolgreichen Prüfung gab es keine neuere Version.</p>
                @endif
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="text-lg font-semibold">Nach neuen Versionen sehen</h3>
                <p class="mt-1 text-sm text-gray-600">
                    @if ($eingeschaltet)
                        Der Server fragt einmal am Tag bei abiplaner-bayern.de nach. Daten der Schule überträgt er dabei nicht.
                        Installiert wird nie von selbst.
                    @else
                        Die tägliche Nachfrage ist ausgeschaltet.
                    @endif
                </p>
                <p class="mt-2 text-sm text-gray-600">
                    Letzte Prüfung: {{ $stand['geprueft_am']?->format('d.m.Y, H:i') ?? 'noch keine' }}
                </p>
                @if ($stand['fehler'] !== null)
                    <p class="mt-2 rounded border border-yellow-200 bg-yellow-50 p-3 text-sm text-yellow-900">
                        {{ $stand['fehler'] }} Hat der Server keinen Internetzugang, sehen Sie bitte selbst nach:
                        <a href="https://github.com/abiplaner/abiplaner/releases/latest" target="_blank" rel="noopener" class="underline">neueste Version auf GitHub</a>.
                    </p>
                @endif
                <div class="mt-4 flex flex-wrap gap-3">
                    <form method="POST" action="{{ route('admin.version.pruefen') }}">
                        @csrf
                        <button type="submit" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Jetzt prüfen</button>
                    </form>
                    <form method="POST" action="{{ route('admin.version.schalten') }}">
                        @csrf
                        <input type="hidden" name="an" value="{{ $eingeschaltet ? 0 : 1 }}">
                        <button type="submit" class="rounded-md bg-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-300">
                            {{ $eingeschaltet ? 'Tägliche Nachfrage ausschalten' : 'Tägliche Nachfrage einschalten' }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

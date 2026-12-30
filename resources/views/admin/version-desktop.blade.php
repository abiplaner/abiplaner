<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Nach Updates suchen</h2>
    </x-slot>

    <div class="py-10">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6" x-data="{ gesucht: false }">
                <p class="text-sm text-gray-600">Installiert</p>
                <p class="text-2xl font-bold text-gray-900">Abiplaner {{ $installiert }}</p>
                <p class="mt-3 text-sm text-gray-600">
                    Abiplaner sucht bei jedem Start von selbst nach einer neuen Version. Installiert wird sie erst, wenn Sie zustimmen.
                    Ihre Daten bleiben erhalten und werden vorher gesichert.
                </p>
                <a href="{{ route('admin.version.desktop-suche') }}" x-on:click="gesucht = true"
                   class="mt-4 inline-block rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Jetzt suchen</a>
                <p x-show="gesucht" x-cloak role="status" class="mt-3 text-sm text-gray-700">
                    Die Suche läuft. Das Ergebnis erscheint gleich in einem eigenen Fenster.
                </p>
            </div>
        </div>
    </div>
</x-app-layout>

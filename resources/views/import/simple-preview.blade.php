<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Jahrgangsliste-Import: Vorschau ({{ $examPeriod->name }})
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">

            <div class="mb-6 bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="text-lg font-semibold mb-2">{{ $originalFilename }}</h3>
                <p class="text-sm text-gray-600">
                    Jahrgangsstufe {{ $grade }} ·
                    {{ count($preview['rows']) }} Namen gelesen ·
                    <span class="text-green-700">{{ $preview['new_count'] }} neu</span> ·
                    <span class="text-gray-500">{{ $preview['existing_count'] }} bereits vorhanden</span>
                </p>
            </div>

            <form action="{{ route('import.simple-process') }}" method="POST" id="importForm">
                @csrf
                <input type="hidden" name="temp_path" value="{{ $tempPath }}">
                <input type="hidden" name="grade" value="{{ $grade }}">
            </form>
            <x-import-leiste form="importForm" :abbrechen-url="route('import.form')"
                             :anzahl="$preview['new_count'] . ' Schüler'"
                             :gesperrt="count($preview['rows']) === 0 ? 'Die Datei enthält keinen Namen.' : null">
                Jahrgangsstufe Q{{ $grade }}
            </x-import-leiste>

            <div class="bg-white shadow-sm sm:rounded-lg overflow-hidden mt-6">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50">
                        <tr class="text-left text-gray-500">
                            <th class="py-2 px-4">Name</th>
                            <th class="py-2 px-4">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach ($preview['rows'] as $row)
                            <tr>
                                <td class="py-1.5 px-4">{{ $row['lastname'] }}, {{ $row['firstname'] }}</td>
                                <td class="py-1.5 px-4 {{ $row['status'] === 'neu' ? 'text-green-700' : 'text-gray-400' }}">
                                    {{ $row['status'] }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>

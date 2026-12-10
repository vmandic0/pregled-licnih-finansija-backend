<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Mesecni izvestaj</title>
    <style>
        body { font-family: Arial, sans-serif; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .summary { margin-top: 20px; }
    </style>
</head>
<body>
    <h1>Mesecni izvestaj - {{ $mesec }}/{{ $godina }}</h1>
    <p><strong>Izvor sredstava:</strong> {{ ($izvor ?? null) === 'kes' ? 'Keš' : (($izvor ?? null) === 'banka' ? 'Banka' : 'Banka i keš') }}</p>
    <table>
        <thead>
            <tr>
                <th>Datum</th>
                <th>Kategorija</th>
                <th>Tip</th>
                <th>Izvor</th>
                <th>Iznos</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transakcije as $t)
            <tr>
                <td>{{ $t->datum }}</td>
                <td>{{ $t->kategorija->naziv }}</td>
                <td>{{ $t->kategorija->tip }}</td>
                <td>{{ $t->izvor === 'kes' ? 'Keš' : 'Banka' }}</td>
                <td>{{ $t->kolicina }}@if($t->valuta_original) ({{ $t->kolicina_original }} {{ $t->valuta_original }})@endif</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    <div class="summary">
        <p><strong>Ukupni prihodi:</strong> {{ $ukupni_prihodi }}</p>
        <p><strong>Ukupni troskovi:</strong> {{ $ukupni_troskovi }}</p>
        <p><strong>Bilans:</strong> {{ $bilans }}</p>
    </div>
</body>
</html>
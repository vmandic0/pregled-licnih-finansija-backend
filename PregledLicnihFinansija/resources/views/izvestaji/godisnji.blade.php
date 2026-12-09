<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Godisnji izvestaj</title>
    <style>
        body { font-family: Arial, sans-serif; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .summary { margin-top: 20px; }
        .pozitivan { color: green; }
        .negativan { color: red; }
    </style>
</head>
<body>
    <h1>Godisnji izvestaj - {{ $godina }}</h1>
    <p><strong>Izvor sredstava:</strong> {{ ($izvor ?? null) === 'kes' ? 'Keš' : (($izvor ?? null) === 'banka' ? 'Banka' : 'Banka i keš') }}</p>
    <table>
        <thead>
            <tr>
                <th>Mesec</th>
                <th>Ukupni prihodi</th>
                <th>Ukupni troskovi</th>
                <th>Bilans</th>
            </tr>
        </thead>
        <tbody>
            @foreach($meseci as $m)
            <tr>
                <td>{{ $m['mesec'] }}</td>
                <td>{{ $m['ukupni_prihodi'] }}</td>
                <td>{{ $m['ukupni_troskovi'] }}</td>
                <td class="{{ $m['bilans'] >= 0 ? 'pozitivan' : 'negativan' }}">
                    {{ $m['bilans'] }}
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    <div class="summary">
        <p><strong>Ukupni prihodi za godinu:</strong> {{ $ukupni_prihodi }}</p>
        <p><strong>Ukupni troskovi za godinu:</strong> {{ $ukupni_troskovi }}</p>
        <p><strong>Godisnji bilans:</strong> {{ $bilans }}</p>
    </div>
</body>
</html>
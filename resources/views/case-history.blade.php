{{--
    One case's history as a PDF (module 13 step 3): the sections of the case's own page, in its
    order, from the values the page reads. Every value is escaped here, the reasons people typed
    among them. DejaVu Sans is the engine's own font, and it has the rupee sign.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 1.5cm 1.8cm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; line-height: 1.45; color: #111; }
        h1 { font-size: 15pt; margin: 0 0 0.2em; }
        h2 { font-size: 11.5pt; margin: 1.2em 0 0.2em; page-break-after: avoid; }
        h3 { font-size: 10pt; margin: 0.8em 0 0.3em; page-break-after: avoid; }
        p { margin: 0 0 0.6em; }
        ul { margin: 0.2em 0 0.4em; padding-left: 1.2em; }
        .quiet { color: #555; }
        .missed { color: #b91c1c; font-weight: bold; }
        .step { margin-bottom: 0.6em; page-break-inside: avoid; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 0.7em; }
        th, td { border: 1px solid #999; padding: 3pt 5pt; vertical-align: top; text-align: left; }
        th { background: #f1f1f1; }
        table.facts th { width: 32%; background: none; font-weight: normal; color: #555; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="quiet">{{ $company }}. {{ $downloaded }}</p>

    <h2>What this case is</h2>
    <table class="facts">
        @foreach ($facts as $label => $value)
            <tr><th>{{ $label }}</th><td @class(['missed' => $label === 'Warning'])>{{ $value }}</td></tr>
        @endforeach
    </table>

    @if ($changes !== [])
        <h3>Changed since it opened</h3>
        <ul>
            @foreach ($changes as $change)
                <li>{{ $change }}</li>
            @endforeach
        </ul>
    @endif

    @if ($handover !== null)
        <h2>The handover settled here</h2>
        <p class="quiet">What moved when this person left, and to whom.</p>
        <table class="facts">
            <tr><th>Taken over by</th><td>{{ $handover['to'] }}</td></tr>
            <tr><th>From</th><td>{{ $handover['on'] }}</td></tr>
            <tr><th>Roles moved</th><td>{{ $handover['moved']['roles'] }}</td></tr>
            <tr><th>People who now report to them</th><td>{{ $handover['moved']['reporting_lines'] }}</td></tr>
        </table>
    @endif

    <h2>Step by step</h2>
    <p class="quiet">Every step of the version this case opened on, whether or not it happened.</p>
    @foreach ($steps as $step)
        <div class="step">
            <strong>{{ $step['step'] }}</strong><br>
            @if ($step['never_happened'] !== null)
                <span class="missed">{{ $step['never_happened'] }}</span>
            @else
                {{ $step['said'] }}
            @endif
            @if ($step['earlier'] !== [])
                <div class="quiet">Earlier at this step:</div>
                <ul class="quiet">
                    @foreach ($step['earlier'] as $earlier)
                        <li>{{ $earlier }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endforeach

    @if ($settlement !== null)
        <h2>Settlement</h2>
        <p class="quiet">Every amount a clearance has claimed from the person leaving or owes them. The net of claims is what the departments raised, not what is paid: payroll applies the wages, the statutory deductions and the limit on what may be deducted.</p>

        @if ($settlement['nothing'] !== null)
            <p class="quiet">{{ $settlement['nothing'] }}</p>
        @endif

        @foreach ([['Claimed from', $settlement['claimed'], true], ['Owed to', $settlement['owed'], false]] as [$heading, $lines, $claims])
            @if ($lines !== [])
                <h3>{{ $heading }} {{ $settlement['person'] }}</h3>
                <table>
                    <thead>
                        <tr>
                            <th>Clearance</th><th>Asked as</th><th>Reason</th><th style="text-align: right;">Amount</th><th>Filed</th><th>Disputed</th>
                            @if ($claims)<th>Leaver told</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td>{{ $line['clearance'] }}</td>
                                <td>{{ $line['question'] }}</td>
                                <td>{{ $line['reason'] }}</td>
                                <td style="text-align: right;">{{ $line['amount'] }}</td>
                                <td>{{ $line['filed'] }}</td>
                                <td>{{ $line['disputed'] }}</td>
                                @if ($claims)<td>{{ $line['told'] }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endforeach

        @if ($settlement['net'] !== null)
            <table class="facts">
                <tr><th>Claimed from {{ $settlement['person'] }}</th><td>{{ $settlement['claimedTotal'] }}</td></tr>
                <tr><th>Owed to {{ $settlement['person'] }}</th><td>{{ $settlement['owedTotal'] }}</td></tr>
                <tr><th><strong>Net of claims</strong></th><td><strong>{{ $settlement['net'] }}</strong></td></tr>
            </table>
        @endif

        @if ($settlement['gratuity'] !== null)
            <p><strong>Gratuity.</strong> {{ $settlement['gratuity'] }}</p>
        @endif
    @endif

    @if ($issued !== [])
        <h2>Documents issued</h2>
        <p class="quiet">Each document exactly as it was issued. The file never changes, whatever happens to the wording afterwards.</p>
        <table>
            <thead>
                <tr><th>Document</th><th>Issued by</th><th>When</th><th>Where it stands</th></tr>
            </thead>
            <tbody>
                @foreach ($issued as $document)
                    <tr>
                        <td>{{ $document['name'] }}</td>
                        <td>{{ $document['by'] }}</td>
                        <td>{{ $document['when'] }}</td>
                        <td>{{ $document['stands'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>What we sent about this case</h2>
    <p class="quiet">Every message this product has sent about this case, and everything sent to your other tools, newest first. "Sent" means our mail server, or the other tool, accepted it. It is not proof that anybody read it.</p>
    @if ($sent === [] && $posted === [])
        <p class="quiet">Nothing has been sent about this case.</p>
    @elseif ($sent !== [])
        <table>
            <thead>
                <tr><th>Message</th><th>Sent to</th><th>Why it went out</th><th>When</th><th>Sent</th><th>What went wrong</th></tr>
            </thead>
            <tbody>
                @foreach ($sent as $message)
                    <tr>
                        <td>{{ $message['name'] }}</td>
                        <td>{{ $message['to'] }}</td>
                        <td>{{ $message['why'] }}</td>
                        <td>{{ $message['when'] }}</td>
                        <td>{{ $message['how'] }}</td>
                        <td>{{ $message['wrong'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($posted !== [])
        <h3>Sent to your other tools</h3>
        <table>
            <thead>
                <tr><th>What we sent</th><th>Sent to</th><th>Step</th><th>When</th><th>Sent</th><th>What came back</th></tr>
            </thead>
            <tbody>
                @foreach ($posted as $post)
                    <tr>
                        <td>{{ $post['message'] }}</td>
                        <td>{{ $post['to'] }}</td>
                        <td>{{ $post['step'] }}</td>
                        <td>{{ $post['when'] }}</td>
                        <td>{{ $post['how'] }}</td>
                        <td>{{ $post['back'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>

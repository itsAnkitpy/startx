{{--
    The Equipment receipt's body, drawn inside the letter page (module 10 step 6, P14).

    Ours, not a client's wording: every value is escaped here, the types and tags a team typed
    among them. The new employee answers it "Received" through the documents link.
--}}
<p>{{ $tokens['letter.issued_on'] }}</p>

<h3>Equipment receipt</h3>

<p>
    {{ $tokens['person.name'] }}<br>
    Employee code: {{ $tokens['person.employee_code'] }}<br>
    Designation: {{ $tokens['person.designation'] }}<br>
    Joining date: {{ $tokens['person.joining_date'] }}
</p>

<p>{{ $tokens['company.name'] }} assigned {{ $tokens['person.name'] }} this equipment on {{ $tokens['person.joining_date'] }}.</p>

<table>
    <thead>
        <tr><th>Type</th><th>Tag</th></tr>
    </thead>
    <tbody>
        @foreach ($items as $item)
            <tr><td>{{ $item['type'] }}</td><td>{{ $item['tag'] }}</td></tr>
        @endforeach
    </tbody>
</table>

<p>By answering "Received", {{ $tokens['person.name'] }} confirms they were given each item above.</p>

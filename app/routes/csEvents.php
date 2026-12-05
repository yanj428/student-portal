<?php
// Community service events posted by clubs.

const CS_EVENT_TEXT_MAX = ['title' => 200, 'club' => 100, 'eventDate' => 100, 'description' => 2000];

// The hosting club's current name and logo, looked up each time so a renamed
// club or a new logo shows on its posts. Posts saved before this matching
// existed are matched by the name they were typed with.
function public_cs_event(array $event, array $clubs): array
{
    $club = Clubs::find($clubs, $event['club'], $event['clubId'] ?? null);
    return [
        'id' => $event['id'],
        'title' => $event['title'],
        'club' => $club ? $club['name'] : $event['club'],
        'clubId' => $club ? $club['id'] : null,
        'clubLogoUrl' => $club ? ($club['logoUrl'] ?? '') : '',
        'eventDate' => $event['eventDate'],
        'description' => $event['description'],
        'signupUrl' => $event['signupUrl'] ?? '',
        'createdAt' => $event['createdAt'] ?? null,
    ];
}

function cs_event_error(?array $body): ?string
{
    $body ??= [];
    if (!Util::isNonEmptyString($body['title'] ?? null)) return 'Event title is required.';
    if (!Util::isNonEmptyString($body['club'] ?? null)) return 'Hosting club is required.';
    if (!Util::isNonEmptyString($body['eventDate'] ?? null)) return 'Date is required.';
    if (!Util::isNonEmptyString($body['description'] ?? null)) return 'Description is required.';
    foreach (CS_EVENT_TEXT_MAX as $field => $max) {
        if (Util::len(trim($body[$field])) > $max) return "$field must be $max characters or fewer.";
    }
    $signupUrl = $body['signupUrl'] ?? null;
    if ($signupUrl !== null && $signupUrl !== '' && !is_string($signupUrl)) return 'Signup link must be text.';
    return Url::validateOptional($signupUrl, 'Signup link');
}

function cs_event_fields(array $body, ?array $matched): array
{
    return [
        'title' => trim($body['title']),
        'club' => $matched ? $matched['name'] : trim($body['club']),
        'clubId' => $matched ? $matched['id'] : null,
        'eventDate' => trim($body['eventDate']),
        'description' => trim($body['description']),
        'signupUrl' => Url::normalize($body['signupUrl'] ?? null),
    ];
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    $list = function () {
        $clubs = Db::read('clubs');
        $events = Db::read('csEvents');
        usort($events, fn($a, $b) => (Util::msFromIso($b['createdAt'] ?? null) ?? 0) <=> (Util::msFromIso($a['createdAt'] ?? null) ?? 0));
        return Response::json(['events' => array_map(fn($e) => public_cs_event($e, $clubs), $events)]);
    };
    $app->get('/api/cs-events', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/cs-events', $admin, $list);

    // What the admin form shows while typing: which club the text means, if
    // any. Registered before the :id routes so 'club-match' can't be read as an id.
    $app->get('/api/admin/cs-events/club-match', $admin, function (Request $req) {
        $name = $req->query['name'] ?? '';
        $club = Clubs::find(Db::read('clubs'), is_string($name) ? $name : '');
        return Response::json(['club' => $club ? ['id' => $club['id'], 'name' => $club['name'], 'logoUrl' => $club['logoUrl'] ?? ''] : null]);
    });

    $app->post('/api/admin/cs-events', $admin, function (Request $req) {
        if ($error = cs_event_error($req->body)) return Response::error($error, 400);
        $clubs = Db::read('clubs');
        $event = [
            'id' => Util::uuid(),
            ...cs_event_fields($req->body, Clubs::find($clubs, $req->body['club'])),
            'createdAt' => Util::nowIso(),
        ];
        Db::write('csEvents', [...Db::read('csEvents'), $event]);
        return Response::json(['event' => public_cs_event($event, $clubs)], 201);
    });

    $app->put('/api/admin/cs-events/:id', $admin, function (Request $req) {
        if ($error = cs_event_error($req->body)) return Response::error($error, 400);
        $events = Db::read('csEvents');
        $clubs = Db::read('clubs');
        foreach ($events as &$event) {
            if ($event['id'] !== $req->params['id']) continue;
            // Keeps the club it was matched to while the name typed is unchanged.
            $club = $req->body['club'];
            $matched = Clubs::find($clubs, $club, trim($club) === $event['club'] ? ($event['clubId'] ?? null) : null);
            $event = [...$event, ...cs_event_fields($req->body, $matched)];
            Db::write('csEvents', $events);
            return Response::json(['event' => public_cs_event($event, $clubs)]);
        }
        return Response::error('Event not found.', 404);
    });

    $app->delete('/api/admin/cs-events/:id', $admin, Lists::delete('csEvents', 'Event not found.'));
};

<?php
// Community service and after-school clubs.

const CLUB_TYPES = ['community-service', 'after-school'];
const CLUB_TEXT_LIMITS = ['mission' => 2000, 'goals' => 2000, 'leaders' => 500, 'contacts' => 500, 'advisor' => 200, 'schedule' => 200, 'meetingDay' => 100, 'meetingTime' => 100];

function public_club(array $club): array
{
    return [
        'id' => $club['id'],
        'type' => $club['type'],
        'name' => $club['name'],
        'mission' => $club['mission'] ?? '',
        'goals' => $club['goals'] ?? '',
        'sdgs' => $club['sdgs'] ?? [],
        'sdgBadges' => Sdgs::badges($club['sdgs'] ?? []),
        'leaders' => $club['leaders'] ?? '',
        'contacts' => $club['contacts'] ?? '',
        'logoUrl' => $club['logoUrl'] ?? '',
        'instagramUrl' => $club['instagramUrl'] ?? '',
        'applicationFormUrl' => $club['applicationFormUrl'] ?? '',
        'meetingDay' => $club['meetingDay'] ?? '',
        'meetingTime' => $club['meetingTime'] ?? '',
        'schedule' => $club['schedule'] ?? '',
        'advisor' => $club['advisor'] ?? '',
        'signupUrl' => $club['signupUrl'] ?? '',
        'serviceHours' => !empty($club['serviceHours']),
        'createdAt' => $club['createdAt'] ?? null,
    ];
}

// Goal numbers typed as "4, 9".
function parse_sdgs(mixed $value): array
{
    if ($value === null || $value === '') return ['sdgs' => []];
    if (!is_string($value)) return ['error' => 'SDG goals must be numbers separated by commas.'];
    $numbers = [];
    foreach (array_filter(array_map('trim', explode(',', $value)), fn($s) => $s !== '') as $s) {
        if (!is_numeric($s) || (float) $s != (int) $s || (int) $s < 1 || (int) $s > 17) {
            return ['error' => 'SDG goals must be numbers from 1 to 17, separated by commas.'];
        }
        $numbers[] = (int) $s;
    }
    return ['sdgs' => array_values(array_unique($numbers))];
}

function read_club_fields(?array $body): array
{
    $body ??= [];
    $type = $body['type'] ?? null;
    $name = $body['name'] ?? null;
    if (!in_array($type, CLUB_TYPES, true)) return ['error' => 'Club type must be either community-service or after-school.'];
    if (!Util::isNonEmptyString($name)) return ['error' => 'Club name is required.'];

    foreach (CLUB_TEXT_LIMITS as $field => $limit) {
        $value = $body[$field] ?? null;
        if ($value === null || $value === '') continue;
        if (!is_string($value)) return ['error' => "$field must be text."];
        if (Util::len(trim($value)) > $limit) return ['error' => "$field must be $limit characters or fewer."];
    }

    $sdgs = parse_sdgs($body['sdgs'] ?? null);
    if (isset($sdgs['error'])) return $sdgs;

    $urlError = Url::validateOptional($body['instagramUrl'] ?? null, 'Instagram link', ['instagram.com'])
        ?? Url::validateOptional($body['applicationFormUrl'] ?? null, 'Application form link')
        ?? Url::validateOptional($body['signupUrl'] ?? null, 'Signup link');
    if ($urlError) return ['error' => $urlError];

    $text = fn(string $field) => is_string($body[$field] ?? null) ? trim($body[$field]) : '';
    return ['fields' => [
        'type' => $type,
        'name' => trim($name),
        'mission' => $text('mission'),
        'goals' => $text('goals'),
        'sdgs' => $sdgs['sdgs'],
        'leaders' => $text('leaders'),
        'contacts' => $text('contacts'),
        'instagramUrl' => Url::normalize($body['instagramUrl'] ?? null),
        'applicationFormUrl' => Url::normalize($body['applicationFormUrl'] ?? null),
        'schedule' => $text('schedule'),
        'meetingDay' => $text('meetingDay'),
        'meetingTime' => $text('meetingTime'),
        'advisor' => $text('advisor'),
        'signupUrl' => Url::normalize($body['signupUrl'] ?? null),
        // An after-school club whose members also do community service (Media
        // Club, say) can be picked on the service hours report form. Community
        // service clubs always can, so it is only stored for after-school ones.
        'serviceHours' => $type === 'after-school' && in_array($body['serviceHours'] ?? null, ['true', true], true),
    ]];
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    // All 17 goals with their badge, for the admin's goal picker.
    $app->get('/api/admin/sdgs', $admin, fn() => Response::json(['goals' => Sdgs::all()]));

    // Sorted as JavaScript's localeCompare sorts, so the order doesn't change.
    $collator = Collator::create('en');
    $list = function (Request $req) use ($collator) {
        $type = $req->query['type'] ?? null;
        $clubs = Db::read('clubs');
        if (is_string($type) && $type !== '') $clubs = array_filter($clubs, fn($c) => $c['type'] === $type);
        usort($clubs, fn($a, $b) => $collator->compare($a['name'], $b['name']));
        return Response::json(['clubs' => array_map('public_club', $clubs)]);
    };
    $app->get('/api/clubs', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/clubs', $admin, $list);

    $app->post('/api/admin/clubs', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'logo', 4, Uploads::CLUB_LOGOS)) return Response::error($error, 400);
        $read = read_club_fields($req->body);
        if (isset($read['error'])) {
            Uploads::discard($req);
            return Response::error($read['error'], 400);
        }
        $club = [
            'id' => Util::uuid(),
            ...$read['fields'],
            'logoUrl' => $req->file ? '/uploads/' . Uploads::CLUB_LOGOS . '/' . $req->file['filename'] : '',
            'createdAt' => Util::nowIso(),
        ];
        Db::write('clubs', [...Db::read('clubs'), $club]);
        return Response::json(['club' => public_club($club)], 201);
    });

    $app->put('/api/admin/clubs/:id', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'logo', 4, Uploads::CLUB_LOGOS)) return Response::error($error, 400);
        $read = read_club_fields($req->body);
        if (isset($read['error'])) {
            Uploads::discard($req);
            return Response::error($read['error'], 400);
        }
        $clubs = Db::read('clubs');
        foreach ($clubs as &$club) {
            if ($club['id'] !== $req->params['id']) continue;
            $previousLogoUrl = $club['logoUrl'] ?? '';
            $club = [...$club, ...$read['fields']];
            if ($req->file) $club['logoUrl'] = '/uploads/' . Uploads::CLUB_LOGOS . '/' . $req->file['filename'];
            elseif ($req->input('removeLogo') === 'true') $club['logoUrl'] = '';
            Db::write('clubs', $clubs);
            if (($club['logoUrl'] ?? '') !== $previousLogoUrl) Uploads::remove($previousLogoUrl, Uploads::CLUB_LOGOS);
            return Response::json(['club' => public_club($club)]);
        }
        Uploads::discard($req);
        return Response::error('Club not found.', 404);
    });

    $app->delete('/api/admin/clubs/:id', $admin, Lists::delete('clubs', 'Club not found.', fn($club) => Uploads::remove($club['logoUrl'] ?? '', Uploads::CLUB_LOGOS)));
};

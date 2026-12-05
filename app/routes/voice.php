<?php
// Student Voice: suggestions to the Student Council.

const VOICE_BODY_MAX = 2000;
const VOICE_TITLE_MAX = 120;
const VOICE_REASON_MAX = 500;
const VOICE_CATEGORIES = ['Suggestion', 'Concern', 'Question', 'Shoutout', 'Other'];

// Suggestions are never shared between students: only the author (so they
// can see whether StuCo approved or rejected it) and admins (who moderate on
// StuCo's behalf) ever see one.
function public_post(array $post): array
{
    return [
        'id' => $post['id'],
        'title' => $post['title'],
        'category' => $post['category'],
        'body' => $post['body'],
        'createdAt' => $post['createdAt'],
        'status' => $post['status'],
        'reason' => $post['status'] === 'pending' ? '' : ($post['reason'] ?? ''),
    ];
}

function admin_post(array $post): array
{
    return [
        'id' => $post['id'],
        'authorName' => $post['authorName'],
        'authorGrade' => $post['authorGrade'],
        'title' => $post['title'],
        'category' => $post['category'],
        'body' => $post['body'],
        'createdAt' => $post['createdAt'],
        'status' => $post['status'],
        'reason' => $post['reason'] ?? '',
    ];
}

function voice_post_error(?array $body): ?string
{
    $title = $body['title'] ?? null;
    $text = $body['body'] ?? null;
    if (!Util::isNonEmptyString($title)) return 'Title is required.';
    if (Util::len($title) > VOICE_TITLE_MAX) return 'Title is too long (max ' . VOICE_TITLE_MAX . ' characters).';
    if (!in_array($body['category'] ?? null, VOICE_CATEGORIES, true)) return 'Please choose a category.';
    if (!Util::isNonEmptyString($text)) return 'Message cannot be empty.';
    if (Util::len($text) > VOICE_BODY_MAX) return 'Message is too long (max ' . VOICE_BODY_MAX . ' characters).';
    return null;
}

function voice_by_created(array $posts, int $direction): array
{
    usort($posts, fn($a, $b) => $direction * ((Util::msFromIso($a['createdAt']) ?? 0) <=> (Util::msFromIso($b['createdAt']) ?? 0)));
    return $posts;
}

return function (App $app): void {
    $student = [Auth::class, 'requireActiveStudent'];
    $admin = [Auth::class, 'requireAdmin'];

    // ---- Students: submit and track your own suggestions ----

    $app->get('/api/voice/posts', $student, function (Request $req) {
        $own = array_filter(Db::read('voicePosts'), fn($p) => $p['authorId'] === $req->student['id']);
        return Response::json(['posts' => array_map('public_post', voice_by_created($own, -1))]);
    });

    $app->post('/api/voice/posts', $student, RateLimit::limited('voicePost', function (Request $req) {
        if ($error = voice_post_error($req->body)) return Response::error($error, 400);
        $student = $req->student;
        $post = [
            'id' => Util::uuid(),
            'authorId' => $student['id'],
            'authorName' => Util::fullName($student),
            'authorGrade' => $student['grade'],
            'title' => trim($req->body['title']),
            'category' => $req->body['category'],
            'body' => trim($req->body['body']),
            'createdAt' => Util::nowIso(),
            'status' => 'pending',
        ];
        Db::write('voicePosts', [...Db::read('voicePosts'), $post]);
        return Response::json(['post' => public_post($post)], 201);
    }));

    // Editing your own suggestion sends it back for review: the content
    // changed, so whatever StuCo decided no longer necessarily applies.
    $app->patch('/api/voice/posts/:id', $student, RateLimit::limited('voicePost', function (Request $req) {
        $posts = Db::read('voicePosts');
        foreach ($posts as &$post) {
            if ($post['id'] !== $req->params['id'] || $post['authorId'] !== $req->student['id']) continue;
            if ($error = voice_post_error($req->body)) return Response::error($error, 400);
            $post = [...$post, 'title' => trim($req->body['title']), 'category' => $req->body['category'], 'body' => trim($req->body['body']), 'status' => 'pending', 'reason' => ''];
            Db::write('voicePosts', $posts);
            return Response::json(['post' => public_post($post)]);
        }
        return Response::error('Suggestion not found.', 404);
    }));

    $app->delete('/api/voice/posts/:id', $student, function (Request $req) {
        $posts = Db::read('voicePosts');
        $next = array_values(array_filter($posts, fn($p) => !($p['id'] === $req->params['id'] && $p['authorId'] === $req->student['id'])));
        if (count($next) === count($posts)) return Response::error('Suggestion not found.', 404);
        Db::write('voicePosts', $next);
        return Response::json(['ok' => true]);
    });

    // ---- Admins: moderate Student Voice on StuCo's behalf ----

    foreach (['pending', 'approved', 'rejected'] as $status) {
        // Oldest first for the review queue (worked through in order); newest
        // first once it's just a record of past decisions.
        $app->get("/api/admin/voice/$status", $admin, fn() => Response::json(['items' => array_map(
            'admin_post',
            voice_by_created(array_filter(Db::read('voicePosts'), fn($p) => $p['status'] === $status), $status === 'pending' ? 1 : -1)
        )]));
    }

    foreach (['approve' => 'approved', 'reject' => 'rejected'] as $action => $status) {
        $app->post("/api/admin/voice/posts/:id/$action", $admin, function (Request $req) use ($status) {
            $posts = Db::read('voicePosts');
            foreach ($posts as &$post) {
                if ($post['id'] !== $req->params['id']) continue;
                // An optional note the student sees next to the decision.
                $reason = $req->input('reason');
                $reason = is_string($reason) ? trim($reason) : '';
                if (Util::len($reason) > VOICE_REASON_MAX) return Response::error('The reason is too long (max ' . VOICE_REASON_MAX . ' characters).', 400);
                $post['status'] = $status;
                $post['reason'] = $reason;
                Db::write('voicePosts', $posts);
                return Response::json(['ok' => true]);
            }
            return Response::error('Suggestion not found.', 404);
        });
    }

    $app->delete('/api/admin/voice/posts/:id', $admin, Lists::delete('voicePosts', 'Suggestion not found.'));
};

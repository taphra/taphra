<?php
namespace App\Controllers;

use App\DataStores\PostDataStore;
use Taphra\Validator;

/**
 * The posts resource. Reading is public; creating needs a token; updating
 * and deleting need the token of the post's author.
 */
class PostsController extends AppController
{
    private const RULES = [
        'title' => 'required|string|min:3|max:255',
        'body'  => 'required|string|max:20000',
    ];

    // GET /api/posts  (newest first, ?page=2 for the next 20)
    public function index(): string
    {
        $page = (new PostDataStore())->query()->orderBy('id', 'desc')->paginate(20, max(1, (int) ($_GET['page'] ?? 1)));
        return $this->json([
            'data'  => $page->items,
            'page'  => $page->currentPage,
            'pages' => $page->lastPage,
            'total' => $page->total,
        ]);
    }

    // GET /api/posts/{id}
    public function show(string $id): string
    {
        $post = PostDataStore::findById((int) $id);
        return $post === null ? $this->apiError(404, 'Post not found') : $this->json($post);
    }

    // POST /api/posts  {"title", "body"}
    public function create(): string
    {
        $user = $this->requireUser();
        $data = $this->input();
        $v = Validator::make($data, self::RULES);
        if ($v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
        }

        $post = PostDataStore::create([
            'user_id' => (int) $user['sub'],
            'title'   => (string) $data['title'],
            'body'    => (string) $data['body'],
        ]);
        return $this->created($post, '/api/posts/' . $post['id']);
    }

    // PUT or PATCH /api/posts/{id}  {"title", "body"}
    public function update(string $id): string
    {
        $user = $this->requireUser();
        $post = PostDataStore::findById((int) $id);
        if ($post === null) {
            return $this->apiError(404, 'Post not found');
        }
        if ((int) $post['user_id'] !== (int) $user['sub']) {
            return $this->apiError(403, 'Only the author can change this post.');
        }

        $data  = $this->input();
        $rules = self::RULES;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'PATCH') {
            // PATCH: only the fields that are sent.
            $rules = array_intersect_key($rules, $data);
        }
        $v = Validator::make($data, $rules);
        if ($rules === [] || $v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $rules === [] ? ['title' => ['Send title or body.']] : $v->errors()]);
        }

        foreach (array_keys($rules) as $field) {
            $post->$field = (string) $data[$field];
        }
        $post->save();
        return $this->json($post);
    }

    // DELETE /api/posts/{id}
    public function destroy(string $id): string
    {
        $user = $this->requireUser();
        $post = PostDataStore::findById((int) $id);
        if ($post === null) {
            return $this->apiError(404, 'Post not found');
        }
        if ((int) $post['user_id'] !== (int) $user['sub']) {
            return $this->apiError(403, 'Only the author can delete this post.');
        }
        $post->delete();
        return $this->noContent();
    }
}

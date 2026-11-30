<?php
namespace App\Controllers;

use App\DataStores\PostDataStore;
use Taphra\Ai\Mcp\McpPrompt;
use Taphra\Ai\Mcp\McpResource;
use Taphra\Ai\Mcp\McpTool;
use Taphra\Ai\Mcp\McpToolException;
use Taphra\Controller;

/**
 * MCP tools, a resource and a prompt for the posts table.
 *
 * Methods with #[McpTool], #[McpResource] or #[McpPrompt] are reached through
 * the MCP server only (stdio or POST /mcp), never through a URL. A tool that
 * throws McpToolException sends its message to the model as a tool error;
 * any other exception is logged and the model gets a generic message.
 *
 * This class is no endpoint: it extends Controller, not McpController, so it
 * has no handle() action. McpController (/mcp) registers it and serves its
 * capabilities; `php taphra mcp:serve` finds it by itself.
 */
class PostsMcpController extends Controller
{
    /**
     * Tool list_posts: up to `limit` posts (clamped to 1 to 100, default 20),
     * newest first, optionally only those of `user_id`.
     *
     * @return list<array<string, mixed>>
     */
    #[McpTool(
        name: 'list_posts',
        description: 'Return the most recent posts, newest first. Optionally only those of one author.',
        inputSchema: [
            'type'       => 'object',
            'properties' => [
                'limit'   => ['type' => 'integer', 'description' => 'Number of posts to return (1 to 100, default 20)'],
                'user_id' => ['type' => 'integer', 'description' => 'Only posts by this author'],
            ],
        ]
    )]
    public function listPosts(array $params): array
    {
        $limit  = max(1, min(100, (int) ($params['limit'] ?? 20)));
        $filter = isset($params['user_id']) ? ['user_id' => (int) $params['user_id']] : [];

        return (new PostDataStore())->find($filter, $limit, 0, 'id', 'DESC')->toArray();
    }

    /**
     * Tool get_post: one post by `id`.
     *
     * @throws McpToolException When no post has that id (the model sees the message).
     */
    #[McpTool(
        name: 'get_post',
        description: 'Fetch one post by its ID.',
        inputSchema: [
            'type'       => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'description' => 'Post ID'],
            ],
            'required' => ['id'],
        ]
    )]
    public function getPost(array $params): array
    {
        $id   = (int) ($params['id'] ?? 0);
        $post = PostDataStore::findById($id);
        if ($post === null) {
            throw new McpToolException("Post {$id} not found");
        }
        return $post->toArray();
    }

    /**
     * Tool create_post: validate title, body and user_id, insert the post and
     * return it as stored (with its id and timestamps).
     *
     * @throws McpToolException When validation fails; the message lists the errors.
     */
    #[McpTool(
        name: 'create_post',
        description: 'Create a post. Returns the new post.',
        inputSchema: [
            'type'       => 'object',
            'properties' => [
                'title'   => ['type' => 'string',  'description' => 'Post title (3 to 255 characters)'],
                'body'    => ['type' => 'string',  'description' => 'Post text'],
                'user_id' => ['type' => 'integer', 'description' => 'Author user ID'],
            ],
            'required' => ['title', 'body', 'user_id'],
        ]
    )]
    public function createPost(array $params): array
    {
        $v = \Taphra\Validator::make($params, [
            'title'   => 'required|string|min:3|max:255',
            'body'    => 'required|string',
            'user_id' => 'required|integer',
        ]);
        if ($v->validate()->fails()) {
            throw new McpToolException('Invalid post: ' . json_encode($v->errors()));
        }

        return PostDataStore::create([
            'user_id' => (int) $params['user_id'],
            'title'   => (string) $params['title'],
            'body'    => (string) $params['body'],
        ])->toArray();
    }

    /**
     * Resource posts://recent: the 10 newest posts, returned in the MCP
     * resource contents shape with the posts as JSON text.
     */
    #[McpResource(uri: 'posts://recent', name: 'Recent posts', description: 'The 10 newest posts as JSON.', mimeType: 'application/json')]
    public function recentPosts(array $params): array
    {
        $posts = (new PostDataStore())->find([], 10, 0, 'id', 'DESC')->toArray();
        return ['contents' => [[
            'uri'      => 'posts://recent',
            'mimeType' => 'application/json',
            'text'     => json_encode($posts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]];
    }

    /**
     * Prompt summarise_post: a user message asking the model to summarise the
     * post with the given `id`, its title and body included.
     *
     * @throws McpToolException When no post has that id.
     */
    #[McpPrompt(
        name: 'summarise_post',
        description: 'A prompt that asks the model to summarise one post.',
        arguments: [['name' => 'id', 'description' => 'Post ID', 'required' => true]]
    )]
    public function summarisePost(array $params): array
    {
        $post = $this->getPost($params);
        return [
            'messages' => [[
                'role'    => 'user',
                'content' => [
                    'type' => 'text',
                    'text' => "Summarise this post in two or three sentences.\n\nTitle: {$post['title']}\n\n{$post['body']}",
                ],
            ]],
        ];
    }
}

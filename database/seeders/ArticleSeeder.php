<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Database\Seeders\Traits\ParsesPhpMyAdminJson;

class ArticleSeeder extends Seeder
{
    use ParsesPhpMyAdminJson;

    /**
     * Run the database seeds.
     * Loads articles and tags from trilogika_laravel.json (PHPMyAdmin backup)
     */
    public function run(): void
    {
        // Seed Tags first
        $this->seedTags();

        // Seed Articles
        $this->seedArticles();

        // Seed Article-Tag relationships
        $this->seedArticleTagRelations();
    }

    /**
     * Seed tags from backup
     */
    private function seedTags(): void
    {
        $tags = $this->getTableDataFromBackup('tags');

        if (empty($tags)) {
            $this->command->warn('No tags found in backup');
            return;
        }

        foreach ($tags as $tagData) {
            Tag::updateOrCreate(
                ['id' => $tagData['id']],
                [
                    'name' => $tagData['name'],
                    'created_at' => $tagData['created_at'] ?? now(),
                    'updated_at' => $tagData['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($tags) . ' tags');
    }

    /**
     * Seed articles from backup
     */
    private function seedArticles(): void
    {
        $articles = $this->getTableDataFromBackup('articles');

        if (empty($articles)) {
            $this->command->warn('No articles found in backup');
            return;
        }

        foreach ($articles as $articleData) {
            Article::updateOrCreate(
                ['id' => $articleData['id']],
                [
                    'title' => $articleData['title'],
                    'content' => $articleData['content'],
                    'image' => $articleData['image'] ?? null,
                    'slug' => $articleData['slug'],
                    'created_at' => $articleData['created_at'] ?? now(),
                    'updated_at' => $articleData['updated_at'] ?? now(),
                ]
            );
        }

        $this->command->info('Seeded ' . count($articles) . ' articles');
    }

    /**
     * Seed article-tag pivot relationships
     */
    private function seedArticleTagRelations(): void
    {
        $articleTags = $this->getTableDataFromBackup('article_tag');

        if (empty($articleTags)) {
            $this->command->warn('No article-tag relationships found in backup');
            return;
        }

        foreach ($articleTags as $relation) {
            DB::table('article_tag')->updateOrInsert(
                [
                    'article_id' => $relation['article_id'],
                    'tag_id' => $relation['tag_id'],
                ],
                []
            );
        }

        $this->command->info('Seeded ' . count($articleTags) . ' article-tag relationships');
    }
}

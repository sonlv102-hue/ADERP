<?php

namespace App\Services\Help;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Đọc danh mục hướng dẫn (config/help_guides.php) + nội dung JSON riêng tư.
 * Liên kết màn hình nghiệp vụ chỉ trả URL khi người dùng qua được mọi middleware "can:" của route đó
 * → không gắn cứng quyền theo vai trò, không lặp danh sách quyền.
 */
class HelpGuideRepository
{
    public const FUNCTIONAL = 'functional';

    public const OPINION = 'opinion';

    public function all(): array
    {
        return config('help_guides', []);
    }

    /** Hướng dẫn người dùng được xem: [key => meta]. */
    public function visibleFor(User $user): array
    {
        return array_filter($this->all(), fn (array $g) => $user->can($g['permission'] ?? 'help.view'));
    }

    public function meta(string $key): array
    {
        return $this->all()[$key] ?? throw new NotFoundHttpException();
    }

    /** Nội dung JSON (null nếu chưa đặt file trên server). */
    public function content(string $key): ?array
    {
        $path = $this->meta($key)['content'] ?? null;
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $data = json_decode(Storage::disk('local')->get($path), true);

        return is_array($data) ? $data : null;
    }

    /** Danh sách nội dung nghiệm thu phẳng: code => [group, title]. Nhóm "decisions" tách riêng. */
    /** Mã theo phần: functional (nghiệm thu chức năng, quyết định phê duyệt) / opinion (ý kiến, không tính vào phê duyệt). */
    public function codes(array $items, string $section): array
    {
        return array_keys(array_filter($items, fn ($i) => $i['section'] === $section));
    }

    public function checklist(?array $content): array
    {
        $items = [];
        foreach ($content['groups'] ?? [] as $g) {
            foreach ($g['items'] ?? [] as $i) {
                $items[$i['code']] = ['code' => $i['code'], 'group' => $g['title'], 'title' => $i['title'], 'section' => self::FUNCTIONAL];
            }
        }
        $dec = $content['decisions'] ?? null;
        foreach ($dec['items'] ?? [] as $i) {
            $items[$i['code']] = ['code' => $i['code'], 'group' => $dec['title'] ?? 'Ý kiến', 'title' => $i['title'], 'section' => self::OPINION];
        }

        return $items;
    }

    /** Gắn URL (hoặc null nếu không có quyền/không tồn tại) cho mọi liên kết trong nội dung. */
    public function withLinks(array $content, User $user): array
    {
        foreach ($content['groups'] ?? [] as $gi => $g) {
            foreach ($g['items'] ?? [] as $ii => $item) {
                $content['groups'][$gi]['items'][$ii]['links'] = array_map(
                    fn (array $l) => ['label' => $l['label'] ?? 'Mở màn hình', 'url' => $this->resolve($l, $user)],
                    $item['links'] ?? []
                );
            }
        }

        return $content;
    }

    private function resolve(array $link, User $user): ?string
    {
        $route = Route::getRoutes()->getByName($link['route'] ?? '');
        if (! $route) {
            return null;
        }
        foreach ($route->gatherMiddleware() as $mw) {
            if (is_string($mw) && str_starts_with($mw, 'can:') && ! $user->can(explode(',', substr($mw, 4))[0])) {
                return null;
            }
        }

        return route($link['route'], $link['params'] ?? []);
    }
}

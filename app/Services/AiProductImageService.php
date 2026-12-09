<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AiProductImageService
{
    private const PLACEHOLDER_FILENAMES = [
        'placeholder.jpg',
        'placeholder.png',
        'no-image.jpg',
        'no-image.png',
        'default.jpg',
        'default.png',
    ];

    private const MAX_IMAGE_DIMENSION = 512;

    private ?float $lastPollinationsRequestAt = null;

    /**
     * Ensure every item in an order payload/collection has a real product image,
     * generating and saving missing images via free AI providers based on product name.
     *
     * @param array|Collection $items
     * @return array|Collection
     */
    public function resolveMissingImagesForOrderItems(array|Collection $items): array|Collection
    {
        $resolvedByProductId = [];
        $startedAt = microtime(true);
        $maxTotalSeconds = max((int) config('services.ai_image.max_total_seconds', 180), 10);

        if ($items instanceof Collection) {
            foreach ($items as $item) {
                if ((microtime(true) - $startedAt) >= $maxTotalSeconds) {
                    Log::info('AI product image generation time budget reached; skipping remaining items.');
                    break;
                }

                $productId = $item->product_id ?? null;
                $currentImage = $item->product_image ?? null;

                if ($this->hasRealProductImage($currentImage)) {
                    continue;
                }

                $generated = $this->resolveForProductId($productId, $resolvedByProductId);
                if ($generated !== null) {
                    $item->product_image = $generated;
                }
            }

            return $items;
        }

        foreach ($items as $index => $item) {
            if ((microtime(true) - $startedAt) >= $maxTotalSeconds) {
                Log::info('AI product image generation time budget reached; skipping remaining items.');
                break;
            }

            $productId = is_array($item) ? ($item['product_id'] ?? null) : ($item->product_id ?? null);
            $currentImage = is_array($item) ? ($item['product_image'] ?? null) : ($item->product_image ?? null);

            if ($this->hasRealProductImage($currentImage)) {
                continue;
            }

            $generated = $this->resolveForProductId($productId, $resolvedByProductId);
            if ($generated !== null) {
                if (is_array($item)) {
                    $items[$index]['product_image'] = $generated;
                } else {
                    $item->product_image = $generated;
                }
            }
        }

        return $items;
    }

    /**
     * Resolve missing/broken images for a collection of Product models within a time budget.
     */
    public function resolveMissingImagesForProducts(iterable $products, int $maxTotalSeconds = 25): void
    {
        $startedAt = microtime(true);
        $budget = max($maxTotalSeconds, 5);

        foreach ($products as $product) {
            if (!$product instanceof Product) {
                continue;
            }

            if ($this->hasRealProductImage($product->product_image)) {
                continue;
            }

            if ((microtime(true) - $startedAt) >= $budget) {
                Log::info('Product image resolution time budget reached for page view; skipping remaining items.');
                break;
            }

            $this->ensureProductImage($product);
        }
    }

    /**
     * Check whether a product_image filename points to an actual non-placeholder file.
     */
    public function hasRealProductImage(?string $filename): bool
    {
        $filename = trim((string) $filename);

        if ($filename === '') {
            return false;
        }

        if (in_array(strtolower($filename), self::PLACEHOLDER_FILENAMES, true)) {
            return false;
        }

        return is_file(public_path('images/products/' . $filename));
    }

    /**
     * Ensure a single product has a real image on disk; generate and save if missing.
     */
    public function ensureProductImage(Product $product): ?string
    {
        if ($this->hasRealProductImage($product->product_image)) {
            return $product->product_image;
        }

        $productName = trim((string) $product->product_name);
        if ($productName === '') {
            return null;
        }

        // 1. Try matching the real official product image on Oreva's website first
        $catalogImage = $this->findOrevaCatalogImage($product);
        if ($catalogImage !== null) {
            $filename = $this->storeProductImage($product->id, $catalogImage['bytes'], 0, 'oreva');
            if ($filename !== null) {
                $product->product_image = $filename;
                $product->save();

                Log::info('Matched real Oreva website product image.', [
                    'product_id' => $product->id,
                    'product_name' => $productName,
                    'matched_title' => $catalogImage['title'],
                    'filename' => $filename,
                ]);

                return $filename;
            }
        }

        // 2. Fall back to website-style AI catalog image generation
        $prompt = $this->buildPrompt($product);
        $generated = $this->generateImageBytes($prompt, $product->id);

        if ($generated === null) {
            return null;
        }

        $filename = $this->storeProductImage(
            $product->id,
            $generated['bytes'],
            $generated['crop_bottom_px'] ?? 0,
            'ai'
        );
        if ($filename === null) {
            return null;
        }

        $product->product_image = $filename;
        $product->save();

        Log::info('Generated AI product image.', [
            'product_id' => $product->id,
            'product_name' => $productName,
            'filename' => $filename,
        ]);

        return $filename;
    }

    /**
     * Resolve and cache missing product image by product ID within a single batch.
     */
    private function resolveForProductId(mixed $productId, array &$resolvedByProductId): ?string
    {
        if (empty($productId)) {
            return null;
        }

        $key = (int) $productId;
        if (array_key_exists($key, $resolvedByProductId)) {
            return $resolvedByProductId[$key];
        }

        $product = Product::find($key);
        if (!$product) {
            $resolvedByProductId[$key] = null;
            return null;
        }

        $resolvedByProductId[$key] = $this->ensureProductImage($product);

        return $resolvedByProductId[$key];
    }

    /**
     * Build a website-aligned Oreva catalog photography prompt from product details.
     */
    private function buildPrompt(Product $product): string
    {
        $rawName = preg_replace('/\s+/', ' ', trim((string) $product->product_name));
        $cleanName = $this->normalizePromptText($rawName);
        $categoryNames = $this->resolveCategoryNames($product);
        $description = $this->cleanDescription($product->product_description ?? null);

        $lowerCategory = strtolower($categoryNames . ' ' . $cleanName);
        $descPart = $description !== '' ? ", details: {$description}" : '';

        if (preg_match('/\b(tile|tiles|porcelain|ceramic|stacked stone)\b/i', $lowerCategory)) {
            $finish = str_contains($lowerCategory, 'gloss') ? 'glossy polished' : (str_contains($lowerCategory, 'matt') ? 'smooth matte' : 'architectural');
            return "Top-down flat square {$finish} porcelain tile surface sample texture for {$cleanName}{$descPart}, edge-to-edge full frame Australian tile catalog swatch photo, natural stone/ceramic pattern, no room, no furniture, no 3D angle, no text, no watermark";
        }

        if (preg_match('/\b(hybrid floor|flooring|floorboard|timber floor|laminate)\b/i', $lowerCategory)) {
            return "Top-down flat square hybrid timber floorboard sample texture for {$cleanName}{$descPart}, realistic Australian wood grain plank surface catalog swatch photo, edge-to-edge full frame, no room, no furniture, no text, no watermark";
        }

        $categoryContext = $categoryNames !== '' ? " ({$categoryNames})" : '';
        return "Official Australian bathroomware e-commerce studio catalog product photo of {$cleanName}{$categoryContext}{$descPart}, single fixture isolated and centered on a pure solid white #FFFFFF studio background, crisp realistic product photography matching modern plumbing catalog style, no room walls, no background props, no text, no watermark";
    }

    /**
     * Search Oreva's live Shopify catalog for an exact/strong product match before using AI.
     *
     * @return array{bytes: string, title: string}|null
     */
    private function findOrevaCatalogImage(Product $product): ?array
    {
        if (!config('services.ai_image.oreva_catalog_lookup', true)) {
            return null;
        }

        $baseUrl = rtrim((string) config('services.ai_image.oreva_base_url', 'https://oreva.com.au'), '/');
        $timeout = max((int) config('services.ai_image.oreva_timeout', 10), 5);

        $queries = $this->buildCatalogSearchQueries($product);
        if (empty($queries)) {
            return null;
        }

        $bestMatch = null;
        $bestScore = 0.0;

        foreach ($queries as $queryInfo) {
            try {
                $response = Http::acceptJson()
                    ->timeout($timeout)
                    ->get("{$baseUrl}/search/suggest.json", [
                        'q' => $queryInfo['term'],
                        'resources[type]' => 'product',
                        'resources[limit]' => 5,
                    ]);

                if (!$response->successful()) {
                    continue;
                }

                $candidates = data_get($response->json(), 'resources.results.products', []);
                if (!is_array($candidates) || empty($candidates)) {
                    continue;
                }

                foreach ($candidates as $candidate) {
                    $title = trim((string) ($candidate['title'] ?? ''));
                    $imageUrl = trim((string) ($candidate['image'] ?? data_get($candidate, 'featured_image.url', '')));
                    $handle = trim((string) ($candidate['handle'] ?? ''));

                    if ($title === '' || $imageUrl === '' || str_contains(strtolower($imageUrl), 'placeholder')) {
                        continue;
                    }

                    $score = $this->scoreCatalogCandidate($product, $title, $handle, $imageUrl, $queryInfo['is_code'], count($candidates));
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = [
                            'title' => $title,
                            'image_url' => $imageUrl,
                        ];
                    }
                }

                if ($bestScore >= 0.90) {
                    break;
                }
            } catch (\Throwable $e) {
                Log::warning('Oreva catalog lookup failed.', [
                    'product_id' => $product->id,
                    'query' => $queryInfo['term'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($bestMatch === null || $bestScore < 0.72) {
            return null;
        }

        try {
            $download = Http::timeout($timeout)->get($bestMatch['image_url']);
            $body = $download->body();
            if ($download->successful() && $body !== '') {
                if (!function_exists('imagecreatefromstring') || @imagecreatefromstring($body) !== false) {
                    return [
                        'bytes' => $body,
                        'title' => $bestMatch['title'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to download matched Oreva catalog image.', [
                'product_id' => $product->id,
                'url' => $bestMatch['image_url'],
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Build ordered search queries (SKU codes first, then product name variants).
     *
     * @return array<int, array{term: string, is_code: bool}>
     */
    private function buildCatalogSearchQueries(Product $product): array
    {
        $queries = [];
        $seen = [];

        $add = function (string $term, bool $isCode) use (&$queries, &$seen) {
            $term = trim($term);
            $key = strtolower($term);
            if ($term === '' || isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $queries[] = ['term' => $term, 'is_code' => $isCode];
        };

        $rawCode = trim((string) ($product->product_code ?? ''));
        if ($rawCode !== '' && !str_starts_with(strtolower($rawCode), 'oreva_')) {
            foreach (preg_split('/[\/,]+/', $rawCode) as $part) {
                $part = trim($part);
                if (strlen($part) >= 4) {
                    $add($part, true);
                }
            }
        }

        $rawName = preg_replace('/\s+/', ' ', trim((string) $product->product_name));
        if ($rawName !== '') {
            $add($rawName, false);
            $strippedTrailingDigits = trim((string) preg_replace('/\d+$/', '', $rawName));
            if ($strippedTrailingDigits !== '' && $strippedTrailingDigits !== $rawName) {
                $add($strippedTrailingDigits, false);
            }
        }

        return array_slice($queries, 0, 4);
    }

    /**
     * Score how well an Oreva Shopify product candidate matches our local product.
     */
    private function scoreCatalogCandidate(
        Product $product,
        string $candidateTitle,
        string $handle,
        string $imageUrl,
        bool $searchedByCode,
        int $resultCount
    ): float {
        $productName = trim((string) $product->product_name);
        if (!$this->areFinishesCompatible($productName, $candidateTitle)) {
            return 0.0;
        }

        $productTokens = $this->tokenizeForMatch($productName);
        $candidateTokens = $this->tokenizeForMatch($candidateTitle);

        if (empty($productTokens) || empty($candidateTokens)) {
            return 0.0;
        }

        $intersection = array_intersect($productTokens, $candidateTokens);
        $productCoverage = count($intersection) / count($productTokens);
        $candidateCoverage = count($intersection) / count($candidateTokens);
        $tokenScore = ($productCoverage + $candidateCoverage) / 2.0;

        // Check direct SKU/code presence in candidate title, handle, or image filename
        $rawCode = trim((string) ($product->product_code ?? ''));
        if ($rawCode !== '' && !str_starts_with(strtolower($rawCode), 'oreva_')) {
            $haystack = strtolower($candidateTitle . ' ' . $handle . ' ' . basename((string) parse_url($imageUrl, PHP_URL_PATH)));
            foreach (preg_split('/[\/,]+/', $rawCode) as $part) {
                $part = strtolower(trim($part));
                if (strlen($part) >= 4 && str_contains($haystack, $part)) {
                    return 0.98;
                }
            }
        }

        if ($searchedByCode && $resultCount === 1 && $productCoverage >= 0.5) {
            return 0.92;
        }

        return $tokenScore;
    }

    /**
     * Prevent matching products with conflicting colors/finishes (e.g. Chrome vs Gold).
     */
    private function areFinishesCompatible(string $nameA, string $nameB): bool
    {
        $finishes = [
            'gold', 'gun metal', 'gunmetal', 'black', 'chrome', 'grey', 'gray',
            'beige', 'beigh', 'white', 'silver', 'bronze', 'nickel',
            'spotted gum', 'oak', 'ash', 'walnut',
        ];

        $lowerA = str_replace('beigh', 'beige', strtolower($nameA));
        $lowerB = str_replace('beigh', 'beige', strtolower($nameB));

        $foundA = [];
        $foundB = [];

        foreach ($finishes as $finish) {
            $norm = $finish === 'gun metal' ? 'gunmetal' : ($finish === 'gray' ? 'grey' : $finish);
            if (str_contains($lowerA, $finish)) {
                $foundA[$norm] = true;
            }
            if (str_contains($lowerB, $finish)) {
                $foundB[$norm] = true;
            }
        }

        if (!empty($foundA) && !empty($foundB)) {
            return !empty(array_intersect_key($foundA, $foundB));
        }

        return true;
    }

    /**
     * Normalize and tokenize a product title for matching.
     *
     * @return array<int, string>
     */
    private function tokenizeForMatch(string $text): array
    {
        $text = strtolower($text);
        $text = str_replace(['beigh', 'tonardo'], ['beige', 'tonardo'], $text);
        $text = preg_replace('/([a-z])\d+\b/', '$1', $text);
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);
        $parts = array_filter(explode(' ', trim($text)), fn ($w) => strlen($w) >= 2);

        return array_values(array_unique($parts));
    }

    private function normalizePromptText(string $text): string
    {
        return str_ireplace(['beigh'], ['Beige'], $text);
    }

    private function cleanDescription(?string $description): string
    {
        $clean = preg_replace('/\s+/', ' ', trim((string) $description));
        if ($clean === '' || in_array(strtolower($clean), ['test', 'na', 'n/a', '-', 'none'], true)) {
            return '';
        }

        return Str::limit($clean, 140, '');
    }

    /**
     * Resolve comma-separated category IDs into readable category names when available.
     */
    private function resolveCategoryNames(Product $product): string
    {
        $rawCategories = trim((string) ($product->product_category ?? ''));
        if ($rawCategories === '') {
            return '';
        }

        $ids = array_values(array_filter(array_map('trim', explode(',', $rawCategories)), 'is_numeric'));
        if (empty($ids)) {
            return '';
        }

        $names = Category::whereIn('id', $ids)->pluck('category_name')->filter()->all();

        return implode(', ', $names);
    }

    /**
     * Generate raw image bytes using the configured free AI provider (auto, pollinations, or aihorde).
     *
     * @return array{bytes: string, crop_bottom_px: int}|null
     */
    private function generateImageBytes(string $prompt, int $productId): ?array
    {
        $provider = strtolower(trim((string) config('services.ai_image.provider', 'auto')));

        if ($provider === 'pollinations') {
            return $this->generateWithPollinations($prompt, $productId);
        }

        if ($provider === 'aihorde') {
            $bytes = $this->generateWithAiHorde($prompt, $productId);
            return $bytes !== null ? ['bytes' => $bytes, 'crop_bottom_px' => 0] : null;
        }

        // 'auto': try fast Pollinations first, fall back to free decentralized AI Horde
        $pollinationsResult = $this->generateWithPollinations($prompt, $productId);
        if ($pollinationsResult !== null) {
            return $pollinationsResult;
        }

        Log::info('Falling back to free AI Horde image provider.', [
            'product_id' => $productId,
        ]);

        $bytes = $this->generateWithAiHorde($prompt, $productId);
        return $bytes !== null ? ['bytes' => $bytes, 'crop_bottom_px' => 0] : null;
    }

    /**
     * Request image generation from Pollinations.ai (uses optional free API key if configured).
     *
     * @return array{bytes: string, crop_bottom_px: int}|null
     */
    private function generateWithPollinations(string $prompt, int $productId): ?array
    {
        $apiKey = trim((string) config('services.pollinations.api_key'));
        $baseUrl = rtrim((string) config('services.pollinations.base_url', 'https://image.pollinations.ai/prompt'), '/');
        $authBaseUrl = rtrim((string) config('services.pollinations.auth_base_url', 'https://gen.pollinations.ai/image'), '/');
        $model = trim((string) config('services.pollinations.model', 'flux')) ?: 'flux';
        $width = max((int) config('services.pollinations.width', 512), 256);
        $height = max((int) config('services.pollinations.height', 512), 256);
        $timeout = max((int) config('services.pollinations.timeout', 50), 10);
        $cooldown = max((int) config('services.pollinations.cooldown_seconds', 4), 0);

        // Anonymous Pollinations stamps a ~28-32px logo badge at the bottom-right; request extra height and crop it cleanly
        $watermarkPaddingPx = $apiKey === '' ? 48 : 0;
        $requestHeight = $height + $watermarkPaddingPx;

        $encodedPrompt = rawurlencode($prompt);
        $url = $apiKey !== ''
            ? "{$authBaseUrl}/{$encodedPrompt}?width={$width}&height={$requestHeight}&nologo=true&model=" . rawurlencode($model) . "&seed={$productId}"
            : "{$baseUrl}/{$encodedPrompt}?width={$width}&height={$requestHeight}&nologo=true&model=" . rawurlencode($model) . "&seed={$productId}";

        $maxAttempts = $apiKey !== '' ? 1 : 2;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Respect Pollinations anonymous cooldown between requests to avoid instant 402 burst limits
            if ($apiKey === '' && $cooldown > 0 && $this->lastPollinationsRequestAt !== null) {
                $elapsed = microtime(true) - $this->lastPollinationsRequestAt;
                if ($elapsed < $cooldown) {
                    usleep((int) round(($cooldown - $elapsed) * 1_000_000));
                }
            }

            try {
                $this->lastPollinationsRequestAt = microtime(true);
                $request = Http::timeout($timeout);
                if ($apiKey !== '') {
                    $request = $request->withToken($apiKey);
                }

                $response = $request->get($url);
                $contentType = strtolower((string) $response->header('Content-Type'));
                $body = $response->body();

                if ($response->successful() && str_starts_with($contentType, 'image/') && $body !== '') {
                    if (!function_exists('imagecreatefromstring') || @imagecreatefromstring($body) !== false) {
                        return [
                            'bytes' => $body,
                            'crop_bottom_px' => $watermarkPaddingPx,
                        ];
                    }
                }

                $status = $response->status();
                Log::warning('Pollinations image generation attempt failed.', [
                    'product_id' => $productId,
                    'attempt' => $attempt,
                    'status' => $status,
                    'content_type' => $contentType,
                ]);

                if ($attempt < $maxAttempts && in_array($status, [402, 429, 503], true)) {
                    sleep(max($cooldown, 3));
                    continue;
                }

                break;
            } catch (\Throwable $e) {
                Log::warning('Pollinations image generation threw an exception.', [
                    'product_id' => $productId,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);
                break;
            }
        }

        return null;
    }

    /**
     * Request image generation from free AI Horde (no API key required).
     */
    private function generateWithAiHorde(string $prompt, int $productId): ?string
    {
        $baseUrl = rtrim((string) config('services.aihorde.base_url', 'https://aihorde.net/api/v2'), '/');
        $apiKey = trim((string) config('services.aihorde.api_key', '0000000000')) ?: '0000000000';
        $width = max((int) config('services.aihorde.width', 512), 256);
        $height = max((int) config('services.aihorde.height', 512), 256);
        $steps = max((int) config('services.aihorde.steps', 12), 8);
        $maxWaitSeconds = max((int) config('services.aihorde.max_wait_seconds', 25), 10);

        $headers = [
            'apikey' => $apiKey,
            'Client-Agent' => 'OrevaSelectionPOS:1.0:laravel',
        ];

        try {
            $submit = Http::withHeaders($headers)
                ->acceptJson()
                ->timeout(20)
                ->post("{$baseUrl}/generate/async", [
                    'prompt' => $prompt,
                    'params' => [
                        'width' => $width,
                        'height' => $height,
                        'steps' => $steps,
                        'n' => 1,
                    ],
                    'nsfw' => false,
                    'r2' => true,
                ]);

            if (!$submit->successful()) {
                Log::warning('AI Horde job submission failed.', [
                    'product_id' => $productId,
                    'status' => $submit->status(),
                    'body' => Str::limit($submit->body(), 300),
                ]);
                return null;
            }

            $jobId = data_get($submit->json(), 'id');
            if (!is_string($jobId) || $jobId === '') {
                return null;
            }

            $deadline = time() + $maxWaitSeconds;
            while (time() < $deadline) {
                sleep(8);

                $check = Http::withHeaders($headers)
                    ->acceptJson()
                    ->timeout(15)
                    ->get("{$baseUrl}/generate/check/{$jobId}");

                if (!$check->successful()) {
                    continue;
                }

                $checkData = $check->json();
                if (!empty($checkData['faulted']) || ($checkData['is_possible'] ?? true) === false) {
                    Log::warning('AI Horde job faulted or impossible.', [
                        'product_id' => $productId,
                        'job_id' => $jobId,
                    ]);
                    return null;
                }

                if (!empty($checkData['done'])) {
                    $status = Http::withHeaders($headers)
                        ->acceptJson()
                        ->timeout(20)
                        ->get("{$baseUrl}/generate/status/{$jobId}");

                    $imageUrl = data_get($status->json(), 'generations.0.img');
                    if (is_string($imageUrl) && $imageUrl !== '') {
                        $download = Http::timeout(30)->get($imageUrl);
                        $body = $download->body();
                        if ($download->successful() && $body !== '') {
                            if (!function_exists('imagecreatefromstring') || @imagecreatefromstring($body) !== false) {
                                return $body;
                            }
                        }
                    }

                    return null;
                }
            }

            Log::warning('AI Horde job timed out before completion.', [
                'product_id' => $productId,
                'job_id' => $jobId,
                'max_wait_seconds' => $maxWaitSeconds,
            ]);
            return null;
        } catch (\Throwable $e) {
            Log::error('AI Horde image generation threw an exception.', [
                'product_id' => $productId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Optimize (crop optional bottom watermark strip, resize to max 512px JPEG) and store on disk.
     */
    private function storeProductImage(int $productId, string $rawBytes, int $cropBottomPx = 0, string $prefix = 'ai'): ?string
    {
        $directory = public_path('images/products');
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            Log::error('Failed to create product images directory.', ['directory' => $directory]);
            return null;
        }

        if (function_exists('imagecreatefromstring')) {
            $source = @imagecreatefromstring($rawBytes);
            if ($source !== false) {
                $origWidth = imagesx($source);
                $origHeight = imagesy($source);
                $effectiveHeight = ($cropBottomPx > 0 && $origHeight > ($cropBottomPx + 64))
                    ? ($origHeight - $cropBottomPx)
                    : $origHeight;

                $scale = min(1.0, self::MAX_IMAGE_DIMENSION / max($origWidth, $effectiveHeight, 1));
                $targetWidth = max(1, (int) round($origWidth * $scale));
                $targetHeight = max(1, (int) round($effectiveHeight * $scale));

                $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
                $white = imagecolorallocate($canvas, 255, 255, 255);
                imagefill($canvas, 0, 0, $white);
                imagecopyresampled(
                    $canvas,
                    $source,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $origWidth,
                    $effectiveHeight
                );

                $filename = $prefix . '_' . $productId . '_' . Str::uuid() . '.jpg';
                $saved = imagejpeg($canvas, $directory . DIRECTORY_SEPARATOR . $filename, 88);

                imagedestroy($canvas);
                imagedestroy($source);

                if ($saved) {
                    return $filename;
                }
            }
        }

        $filename = $prefix . '_' . $productId . '_' . Str::uuid() . '.png';
        if (file_put_contents($directory . DIRECTORY_SEPARATOR . $filename, $rawBytes) !== false) {
            return $filename;
        }

        Log::error('Failed to write generated AI product image to disk.', ['product_id' => $productId]);
        return null;
    }
}

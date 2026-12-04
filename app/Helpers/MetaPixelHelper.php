<?php

namespace App\Helpers;

use App\Models\Program;

/**
 * Meta Pixel Helper Class
 * 
 * Provides utility methods for tracking Meta Pixel events throughout the application.
 * This helper simplifies the process of building event data for various tracking scenarios.
 */
class MetaPixelHelper
{
    /**
     * Build event data based on event type
     * 
     * @param string $type Event type (ViewContent, Lead, CompleteRegistration, etc.)
     * @param array $data Custom data for the event
     * @return array Formatted event data for Meta Pixel
     */
    public static function buildEventData($type, $data = [])
    {
        $events = [
            // Triggered when user views a program/product
            'ViewContent' => [
                'content_name' => $data['name'] ?? '',
                'content_category' => $data['category'] ?? '',
                'content_ids' => $data['ids'] ?? [],
                'content_type' => 'product',
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
            ],

            // Triggered when user submits a contact form or lead form
            'Lead' => [
                'content_name' => $data['form_name'] ?? '',
                'content_category' => $data['category'] ?? 'contact',
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
            ],

            // Triggered when registration is completed
            'CompleteRegistration' => [
                'content_name' => $data['program_name'] ?? '',
                'status' => $data['status'] ?? 'completed',
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
            ],

            // Triggered when user initiates checkout process
            'InitiateCheckout' => [
                'content_ids' => $data['program_ids'] ?? [],
                'content_name' => $data['program_name'] ?? '',
                'num_items' => $data['num_items'] ?? 1,
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
            ],

            // Triggered when purchase is completed
            'Purchase' => [
                'content_ids' => $data['program_ids'] ?? [],
                'content_name' => $data['program_name'] ?? '',
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
                'order_id' => $data['order_id'] ?? '',
            ],

            // Triggered when user searches
            'Search' => [
                'search_string' => $data['search_query'] ?? '',
                'content_category' => $data['category'] ?? '',
            ],

            // Triggered when user adds to cart (for future use)
            'AddToCart' => [
                'content_name' => $data['name'] ?? '',
                'content_ids' => $data['ids'] ?? [],
                'content_type' => 'product',
                'value' => $data['value'] ?? 0,
                'currency' => 'IDR',
            ],
        ];

        return $events[$type] ?? [];
    }

    /**
     * Event ViewContent halaman detail program.
     *
     * Urutan key dan tipe nilai dipertahankan persis seperti yang sebelumnya
     * dibangun di view, karena dipakai untuk optimasi iklan Meta.
     *
     * content_category: nama kategori program ("Induk > Anak" bila kategori
     * punya induk); 'Program' bila program tidak punya kategori.
     *
     * @return array<string, mixed>
     */
    public static function programViewContent(Program $program): array
    {
        // Eager load eksplisit (bukan lazy loading), aman dari preventLazyLoading.
        $program->loadMissing('category.parent');

        return [
            'content_name' => $program->title ?? 'Unknown Program',
            'content_ids' => [strval($program->id ?? 'unknown')],
            'content_type' => 'product',
            'content_category' => self::programCategoryName($program),
            'value' => (float) ($program->harga ?? 0),
            'currency' => 'IDR',
        ];
    }

    /**
     * Nama kategori untuk content_category: "Induk > Anak" bila punya induk,
     * nama kategori bila tanpa induk, 'Program' bila tanpa kategori / nama kosong.
     */
    private static function programCategoryName(Program $program): string
    {
        $kategori = $program->category;
        $nama = trim((string) ($kategori->name ?? ''));
        if ($nama === '') {
            return 'Program';
        }

        $induk = trim((string) ($kategori->parent->name ?? ''));

        return $induk !== '' ? $induk.' > '.$nama : $nama;
    }

    /**
     * Track custom event
     * 
     * @param string $eventName Custom event name
     * @param array $eventData Event data
     * @return string JavaScript code for tracking
     */
    public static function trackCustomEvent($eventName, $eventData = [])
    {
        $jsonData = json_encode($eventData);
        return "<script>fbq('trackCustom', '{$eventName}', {$jsonData});</script>";
    }

    /**
     * Check if Meta Pixel is enabled
     * 
     * @return bool
     */
    public static function isEnabled()
    {
        return config('tracking.meta_pixel.enabled', false) && 
               !empty(config('tracking.meta_pixel.pixel_id'));
    }

    /**
     * Get Pixel ID
     * 
     * @return string
     */
    public static function getPixelId()
    {
        return config('tracking.meta_pixel.pixel_id', '');
    }

    /**
     * Pixel ID Meta selalu berupa 5-20 digit angka.
     */
    public static function isValidPixelId(mixed $id): bool
    {
        return (is_string($id) || is_int($id)) && preg_match('/^\d{5,20}$/', (string) $id) === 1;
    }

    /**
     * Get Pixel ID with priority: program-specific > global > none
     * 
     * @param \App\Models\Program|null $program
     * @return string|null
     */
    public static function getPixelIdForProgram($program = null)
    {
        // Priority 1: Program-specific pixel (if program has meta_pixel_id)
        // Nilai lama yang tidak valid (bukan 5-20 digit) diabaikan: pakai pixel global.
        if ($program && self::isValidPixelId($program->meta_pixel_id)) {
            return (string) $program->meta_pixel_id;
        }
        
        // Priority 2: Global pixel from config (if enabled)
        if (self::isEnabled()) {
            return config('tracking.meta_pixel.pixel_id');
        }
        
        // Priority 3: No tracking
        return null;
    }

    /**
     * Check if pixel tracking is enabled for a specific program
     * 
     * @param \App\Models\Program|null $program
     * @return bool
     */
    public static function isEnabledForProgram($program = null)
    {
        return !empty(self::getPixelIdForProgram($program));
    }
}

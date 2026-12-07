<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pengurutan DataTables server-side yang aman.
 *
 * Dipakai lewat ->order(fn ($q) => DataTableOrder::apply(...)) pada
 * datatables()->eloquent($query). Alasannya:
 *  - Kolom turunan (No., aksi, badge) tidak boleh masuk ORDER BY. SQLite diam-diam
 *    menganggapnya string, tetapi MySQL menolaknya dengan error "Unknown column".
 *  - Urutan bawaan di query dasar (mis. created_at desc) akan menjadi urutan UTAMA
 *    dan membuat klik header kolom tidak berpengaruh. Di sini urutan pilihan user
 *    didahulukan, dan urutan bawaan hanya menjadi tie-breaker agar paging stabil.
 */
final class DataTableOrder
{
    /**
     * @param  Builder  $query
     * @param  array<string, string|Closure|null>  $sortable  nama kolom DataTables (name atau data)
     *                                                        => SQL ('$1' diganti arah) atau Closure(query, arah);
     *                                                        null = ikut urutan bawaan. Kolom lain diabaikan.
     * @param  string  $default  SQL urutan bawaan / tie-breaker, mis. 'pesan_programs.created_at desc, pesan_programs.id desc'
     */
    public static function apply($query, array $sortable, string $default): void
    {
        $request = request();

        foreach ((array) $request->input('order', []) as $order) {
            $index = $order['column'] ?? null;
            $column = $request->input("columns.{$index}");

            if (! is_array($column) || ($column['orderable'] ?? 'true') !== 'true') {
                continue;
            }

            $name = ($column['name'] ?? '') !== '' ? $column['name'] : ($column['data'] ?? null);

            if (! is_string($name) || ! array_key_exists($name, $sortable) || $sortable[$name] === null) {
                continue;
            }

            $direction = strtolower((string) ($order['dir'] ?? '')) === 'asc' ? 'asc' : 'desc';
            $rule = $sortable[$name];

            if ($rule instanceof Closure) {
                $rule($query, $direction);
            } else {
                $query->orderByRaw(str_replace('$1', $direction, $rule));
            }
        }

        $query->orderByRaw($default);
    }
}

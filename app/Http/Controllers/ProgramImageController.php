<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProgramImageController extends Controller
{
    /**
     * Handle FilePond image upload.
     * Returns the stored file path as plain text (FilePond requirement).
     */
    public function upload(Request $request)
    {
        try {
            // Log incoming request for debugging
            Log::info('FilePond upload request', [
                'all_files' => $request->allFiles(),
            ]);

            // FilePond sends file - could be as 'content_images' or 'content_images.0' (array)
            $file = null;
            
            // Try to get file from various possible field names
            if ($request->hasFile('content_images')) {
                $file = $request->file('content_images');
                // If it's an array, get the first element
                if (is_array($file)) {
                    $file = $file[0] ?? null;
                }
            }
            
            if (!$file) {
                Log::error('No file found in request');
                return response('No file uploaded', 400)
                    ->header('Content-Type', 'text/plain');
            }
            
            // Validate file manually
            $allowedMimes = ['image/jpeg', 'image/png', 'image/jpg', 'image/gif', 'image/webp'];
            if (!in_array($file->getMimeType(), $allowedMimes)) {
                Log::error('Invalid file type', ['mime' => $file->getMimeType()]);
                return response('Invalid file type: ' . $file->getMimeType(), 422)
                    ->header('Content-Type', 'text/plain');
            }
            
            if ($file->getSize() > 5120 * 1024) { // 5MB
                return response('File too large (max 5MB)', 422)
                    ->header('Content-Type', 'text/plain');
            }

            $filename = date('YmdHis') . '_' . Str::random(8) . '.' . $file->getClientOriginalExtension();
            
            // Store to storage/app/public/program-content/
            $path = $file->storeAs('program-content', $filename, 'public');
            
            Log::info('FilePond upload success', ['path' => $path]);
            
            // Return the path as plain text (FilePond expects this)
            return response($path, 200)
                ->header('Content-Type', 'text/plain');
                
        } catch (\Exception $e) {
            Log::error('FilePond upload error', ['message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response('Upload failed: ' . $e->getMessage(), 500)
                ->header('Content-Type', 'text/plain');
        }
    }

    /**
     * Handle FilePond image deletion (revert).
     */
    public function delete(Request $request)
    {
        $path = $request->getContent();
        
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
            return response('Deleted', 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('File not found', 404)
            ->header('Content-Type', 'text/plain');
    }
}

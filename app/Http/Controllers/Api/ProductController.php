<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::query();

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return $query->with('category')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')],
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'product_type' => ['required', Rule::in(['drink', 'food', 'packaged', 'other'])],
            'is_active' => ['sometimes', 'boolean'],
            'show_in_menu' => ['sometimes', 'boolean'],
            'is_tax_exempt' => ['sometimes', 'boolean'],
            'is_discountable' => ['sometimes', 'boolean'],
        ]);
    
        if (! empty($data['category_id'])) {
            $this->assertCategoryBelongsToCafe($data['category_id']);
        }
    
        $product = Product::create($data);
    
        return response()->json($product, 201);
    }

    public function show(Product $product)
    {
        return $product->load('category');
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate([
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'product_type' => ['sometimes', 'required', Rule::in(['drink', 'food', 'packaged', 'other'])],
            'is_active' => ['sometimes', 'boolean'],
            'show_in_menu' => ['sometimes', 'boolean'],
            'is_discountable' => ['sometimes', 'boolean'],
        ]);

        if (! empty($data['category_id'])) {
            $this->assertCategoryBelongsToCafe($data['category_id']);
        }

        $product->update($data);

        return $product;
    }

    public function destroy(Product $product)
    {
        $imagePath = $product->image_path;
        $product->delete();
        $this->deleteProductImage($imagePath);

        return response()->json(null, 204);
    }


    public function uploadImage(Request $request, Product $product)
    {
        $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'image.required' => 'عکسی انتخاب نشده است.',
            'image.mimes' => 'فقط عکس jpg، png یا webp مجاز است.',
            'image.max' => 'حجم عکس نباید بیشتر از ۵ مگابایت باشد.',
            'image.uploaded' => 'آپلود عکس انجام نشد (حجم بیش از حد مجاز سرور).',
        ]);

        $path = $this->saveProductImage($request->file('image'), (int) $product->cafe_id);

        $old = $product->image_path;
        $product->forceFill(['image_path' => $path])->save();
        $this->deleteProductImage($old);

        return $product->fresh();
    }

    /**
     * حذف عکس محصول: DELETE /products/{product}/image
     */
    public function destroyImage(Product $product)
    {
        $old = $product->image_path;
        $product->forceFill(['image_path' => null])->save();
        $this->deleteProductImage($old);

        return $product->fresh();
    }

    /**
     * عکس را باز می‌کند، به حداکثر ۶۰۰ پیکسل کوچک می‌کند و (اگر GD پشتیبانی کند) WebP ذخیره می‌کند.
     * مسیر نسبی (نسبت به پوشه‌ی public) را برمی‌گرداند.
     */
    private function saveProductImage(UploadedFile $file, int $cafeId): string
    {
        $real = $file->getRealPath();
        $info = @getimagesize($real);

        // فایل واقعاً عکس نیست یا ابعادش آن‌قدر بزرگ است که حافظه‌ی سرور را پر می‌کند
        if (! $info || ($info[0] * $info[1]) > 25000000) {
            throw ValidationException::withMessages(['image' => 'عکس معتبر نیست یا ابعادش بیش از حد بزرگ است.']);
        }

        $src = @imagecreatefromstring(file_get_contents($real));
        if (! $src) {
            throw ValidationException::withMessages(['image' => 'عکس قابل خواندن نیست.']);
        }

        // عکس‌های موبایل: چرخش اصلی را از EXIF می‌خوانیم
        if (($info[2] ?? null) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($real);
            $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 0] ?? 0;
            if ($angle !== 0) {
                $rotated = imagerotate($src, $angle, 0);
                if ($rotated) {
                    $src = $rotated;
                }
            }
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 600 / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $useWebp = function_exists('imagewebp');
        $dst = imagecreatetruecolor($nw, $nh);

        if ($useWebp) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        } else {
            // JPEG شفافیت ندارد؛ پس‌زمینه‌ی سفید
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $dir = public_path("uploads/products/{$cafeId}");
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw ValidationException::withMessages(['image' => 'ساخت پوشه‌ی ذخیره‌ی عکس ممکن نشد.']);
        }

        $name = Str::random(32) . ($useWebp ? '.webp' : '.jpg');
        $ok = $useWebp ? imagewebp($dst, "{$dir}/{$name}", 82) : imagejpeg($dst, "{$dir}/{$name}", 85);
        if (! $ok) {
            throw ValidationException::withMessages(['image' => 'ذخیره‌ی عکس انجام نشد.']);
        }

        return "uploads/products/{$cafeId}/{$name}";
    }

    private function deleteProductImage(?string $path): void
    {
        // فقط فایل‌های داخل پوشه‌ی خود عکس‌ها پاک می‌شوند
        if ($path && str_starts_with($path, 'uploads/products/') && ! str_contains($path, '..')) {
            @unlink(public_path($path));
        }
    }    

    protected function assertCategoryBelongsToCafe(int $categoryId): void
    {
        // چون ProductCategory هم از BelongsToCafe استفاده می‌کنه،
        // اگه دسته‌بندی متعلق به کافه‌ی دیگه‌ای باشه، اصلاً پیدا نمی‌شه (404)
        ProductCategory::findOrFail($categoryId);
    }
}
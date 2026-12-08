<?php

namespace App\Services\ProductImport;

use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class CatalogueSpreadsheet
{
    public const IMAGE_SLOTS = 4;

    /**
     * @var list<string>
     */
    public const HEADERS = [
        'schema_version',
        'product_id',
        'variant_id',
        'external_id',
        'name',
        'name_ar',
        'image_1',
        'image_2',
        'image_3',
        'image_4',
        'variant_image_1',
        'variant_image_2',
        'variant_image_3',
        'variant_image_4',
        'brand',
        'categories',
        'gender',
        'slug',
        'sku',
        'barcode',
        'short_description',
        'short_description_ar',
        'description',
        'description_ar',
        'ingredients',
        'ingredients_ar',
        'how_to_use',
        'how_to_use_ar',
        'size',
        'unit',
        'has_variants',
        'variant_type',
        'option_name',
        'option_name_ar',
        'variant_sku',
        'variant_barcode',
        'price',
        'cost',
        'compare_at_price',
        'stock',
        'show_first',
        'variant_active',
        'status',
        'content_approved',
        'missing_fields',
    ];

    /**
     * @param  \Illuminate\Support\Collection<int, Product>|iterable<Product>  $products
     * @return list<list<string|int|null>>
     */
    public function rows(iterable $products): array
    {
        return $this->table($products)['rows'];
    }

    /**
     * Text rows plus the pictures anchored to image columns.
     *
     * @param  \Illuminate\Support\Collection<int, Product>|iterable<Product>  $products
     * @return array{rows: list<list<string|int|null>>, images: list<array{row: int, column: int, bytes: string, extension: string}>}
     */
    public function table(iterable $products): array
    {
        $rows = [];
        $images = [];

        foreach ($products as $product) {
            $product->loadMissing(['brand', 'categories', 'images', 'variants.images']);
            $productPictures = $this->galleryPaths($product->images);
            $shared = [
                ProductPayloadNormalizer::SCHEMA,
                $product->id,
                '',
                $product->import_meta['external_id'] ?? '',
                $product->name,
                $product->name_ar,
                ...array_fill(0, self::IMAGE_SLOTS * 2, ''),
                $product->brand?->name,
                $product->categories->pluck('name')->implode(', '),
                $product->gender?->value,
                $product->slug,
                $product->sku,
                $product->has_variants ? '' : $product->barcode,
                $product->short_description,
                $product->short_description_ar,
                $product->description,
                $product->description_ar,
                $product->ingredients,
                $product->ingredients_ar,
                $product->how_to_use,
                $product->how_to_use_ar,
                $product->size,
                $product->unit,
                $product->has_variants ? 'true' : 'false',
                $product->import_meta['variant_type'] ?? '',
            ];

            if (! $product->has_variants) {
                $rows[] = [
                    ...$shared,
                    '',
                    '',
                    '',
                    '',
                    $this->number($product->price),
                    $this->number($product->cost_price),
                    $this->number($product->compare_at_price),
                    $product->stock_quantity === null ? '' : (string) $product->stock_quantity,
                    '',
                    '',
                    $product->status?->value,
                    $product->content_approved_at ? 'true' : 'false',
                    implode('|', $product->readiness_issues ?? []),
                ];
                $this->placeImages($images, count($rows) - 1, 'image_', $productPictures);

                continue;
            }

            $firstVariantRow = true;
            foreach ($product->variants as $variant) {
                $rows[] = [
                    ...$shared,
                    $variant->name,
                    $variant->name_ar,
                    $variant->sku,
                    $variant->barcode,
                    $this->number($variant->price),
                    $this->number($variant->cost_price),
                    $this->number($variant->compare_at_price),
                    $variant->stock_quantity === null ? '' : (string) $variant->stock_quantity,
                    $variant->is_default ? 'true' : 'false',
                    $variant->is_active ? 'true' : 'false',
                    $product->status?->value,
                    $product->content_approved_at ? 'true' : 'false',
                    implode('|', $product->readiness_issues ?? []),
                ];
                $rowIndex = count($rows) - 1;
                if ($firstVariantRow) {
                    $this->placeImages($images, $rowIndex, 'image_', $productPictures);
                    $firstVariantRow = false;
                }
                $this->placeImages(
                    $images,
                    $rowIndex,
                    'variant_image_',
                    $this->galleryPaths($variant->images, $variant->image_path)
                );
            }
        }

        return [
            'rows' => $rows,
            'images' => $images,
        ];
    }

    /**
     * @param  list<list<string|int|null>>  $rows
     */
    public function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADERS);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($value) => $this->guard((string) ($value ?? '')), $row));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv === false ? '' : $csv;
    }

    /**
     * @param  list<list<string|int|null>>  $rows
     * @param  list<array{row: int, column: int, bytes: string, extension: string}>  $images
     */
    public function toXlsx(array $rows, array $images = []): string
    {
        $sheetRows = [self::HEADERS];
        foreach ($rows as $row) {
            $sheetRows[] = array_map(fn ($value) => (string) ($value ?? ''), $row);
        }

        $tallRows = [];
        foreach ($images as $image) {
            $tallRows[(int) $image['row']] = true;
        }

        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        if ($images !== []) {
            $first = array_search('image_1', self::HEADERS, true);
            $last = array_search('variant_image_'.self::IMAGE_SLOTS, self::HEADERS, true);
            if ($first !== false && $last !== false) {
                $sheet .= '<cols><col min="'.($first + 1).'" max="'.($last + 1).'" width="18" customWidth="1"/></cols>';
            }
        }
        $sheet .= '<sheetData>';
        foreach ($sheetRows as $index => $row) {
            $height = $index > 0 && isset($tallRows[$index - 1]) ? ' ht="110" customHeight="1"' : '';
            $sheet .= '<row r="'.($index + 1).'"'.$height.'>';
            foreach (array_values($row) as $column => $value) {
                $ref = $this->columnLetter($column).($index + 1);
                $sheet .= '<c r="'.$ref.'" t="inlineStr"><is><t>'
                    .$this->xml((string) $value)
                    .'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData>';
        if ($images !== []) {
            $sheet .= '<drawing r:id="rId1"/>';
        }
        $sheet .= '</worksheet>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="jpg" ContentType="image/jpeg"/>'
            .'<Default Extension="png" ContentType="image/png"/>'
            .'<Default Extension="gif" ContentType="image/gif"/>'
            .'<Default Extension="webp" ContentType="image/webp"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        if ($images !== []) {
            $contentTypes .= '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
        }
        $contentTypes .= '</Types>';

        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Products" sheetId="1" r:id="rId1"/></sheets></workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';

        $tmp = tempnam(sys_get_temp_dir(), 'ao-xlsx-');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        if ($images !== []) {
            $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', $this->sheetDrawingRels());
            $zip->addFromString('xl/drawings/drawing1.xml', $this->drawingXml($images));
            $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', $this->drawingRels($images));
            foreach (array_values($images) as $index => $image) {
                $extension = $this->imageExtension((string) ($image['extension'] ?? 'jpg'));
                $zip->addFromString('xl/media/image'.($index + 1).'.'.$extension, (string) $image['bytes']);
            }
        }
        $zip->close();

        $binary = file_get_contents($tmp);
        @unlink($tmp);

        return $binary === false ? '' : $binary;
    }

    /**
     * @return array{schema_version: string, products: list<array<string, mixed>>}
     */
    public function productsFromCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $header = fgetcsv($handle);
        if (! is_array($header) || ! in_array('schema_version', $header, true) || ! in_array('name', $header, true)) {
            fclose($handle);
            throw new \InvalidArgumentException('This CSV is not an Aura & Oath product export.');
        }

        $records = [];
        while (($row = fgetcsv($handle)) !== false) {
            if ($row === [null] || $row === false) {
                continue;
            }
            $assoc = [];
            foreach ($header as $index => $column) {
                $assoc[(string) $column] = isset($row[$index]) ? $this->unguard((string) $row[$index]) : '';
            }
            if (trim((string) ($assoc['name'] ?? '')) === '' && trim((string) ($assoc['option_name'] ?? '')) === '') {
                continue;
            }
            $records[] = $assoc;
        }
        fclose($handle);

        return $this->groupRecords($records);
    }

    /**
     * @return array{schema_version: string, products: list<array<string, mixed>>}
     */
    public function productsFromXlsx(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ao-xlsx-in-');
        file_put_contents($tmp, $binary);
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new \InvalidArgumentException('The spreadsheet could not be opened.');
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        if (! is_string($sheet) || $sheet === '') {
            $zip->close();
            @unlink($tmp);
            throw new \InvalidArgumentException('The spreadsheet has no worksheet.');
        }

        $shared = $this->sharedStrings($zip);
        $embedded = $this->embeddedImages($zip);
        $zip->close();
        @unlink($tmp);

        $xml = simplexml_load_string($sheet);
        if ($xml === false) {
            throw new \InvalidArgumentException('The spreadsheet worksheet is invalid.');
        }

        $matrix = [];
        foreach ($xml->sheetData->row as $row) {
            $values = [];
            $sheetRow = (int) $row['r'] - 1;
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                $column = preg_replace('/\d+/', '', $ref) ?? 'A';
                $index = $this->columnIndex($column);
                $values[$index] = $this->cellText($cell, $shared);
            }
            if ($values !== []) {
                ksort($values);
                $matrix[$sheetRow] = $values;
            }
        }

        if ($matrix === [] || ! isset($matrix[0])) {
            throw new \InvalidArgumentException('The spreadsheet is empty.');
        }

        ksort($matrix);
        $header = array_map('strval', $matrix[0]);
        unset($matrix[0]);
        if (! in_array('schema_version', $header, true)) {
            throw new \InvalidArgumentException('This spreadsheet is not an Aura & Oath product export.');
        }

        $width = count($header);
        $records = [];
        foreach ($matrix as $sheetRow => $values) {
            $assoc = [];
            for ($i = 0; $i < $width; $i++) {
                $assoc[$header[$i]] = (string) ($values[$i] ?? '');
            }
            $assoc['_images'] = [];
            foreach ($embedded[$sheetRow] ?? [] as $image) {
                $column = $header[$image['column_index']] ?? '';
                if (! preg_match('/^(?:variant_)?image_\d+$/', $column)) {
                    continue;
                }
                $assoc['_images'][] = [
                    'column' => $column,
                    'bytes' => $image['bytes'],
                    'extension' => $image['extension'],
                ];
            }
            if (trim($assoc['name'] ?? '') === '' && $assoc['_images'] === []) {
                continue;
            }
            if (trim($assoc['name'] ?? '') === '') {
                continue;
            }
            $records[] = $assoc;
        }

        return $this->groupRecords($records);
    }

    /**
     * @param  list<array<string, string>>  $records
     * @return array{schema_version: string, products: list<array<string, mixed>>}
     */
    protected function groupRecords(array $records): array
    {
        $groups = [];
        foreach ($records as $record) {
            $key = trim($record['product_id'] ?? '') !== ''
                ? 'id:'.$record['product_id']
                : 'name:'.mb_strtolower(trim($record['name'] ?? '')).'|'.mb_strtolower(trim($record['brand'] ?? ''));

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'schema_version' => $record['schema_version'] ?? ProductPayloadNormalizer::SCHEMA,
                    'catalogue_product_id' => $record['product_id'] ?? null,
                    'external_id' => $record['external_id'] ?? null,
                    'name' => $record['name'] ?? null,
                    'name_ar' => $record['name_ar'] ?? null,
                    'brand' => $record['brand'] ?? null,
                    'categories' => $record['categories'] ?? null,
                    'gender' => $record['gender'] ?? null,
                    'slug' => $record['slug'] ?? null,
                    'sku' => $record['sku'] ?? null,
                    'barcode' => $record['barcode'] ?? null,
                    'short_description' => $record['short_description'] ?? null,
                    'short_description_ar' => $record['short_description_ar'] ?? null,
                    'description' => $record['description'] ?? null,
                    'description_ar' => $record['description_ar'] ?? null,
                    'ingredients' => $record['ingredients'] ?? null,
                    'ingredients_ar' => $record['ingredients_ar'] ?? null,
                    'how_to_use' => $record['how_to_use'] ?? null,
                    'how_to_use_ar' => $record['how_to_use_ar'] ?? null,
                    'size' => $record['size'] ?? null,
                    'unit' => $record['unit'] ?? null,
                    'has_variants' => $this->truthy($record['has_variants'] ?? ''),
                    'variant_type' => $record['variant_type'] ?? null,
                    'price' => $record['price'] ?? null,
                    'cost' => $record['cost'] ?? null,
                    'compare_at_price' => $record['compare_at_price'] ?? null,
                    'stock' => $record['stock'] ?? null,
                    'spreadsheet_images' => [],
                    'variants' => [],
                ];
            }

            $groups[$key]['spreadsheet_images'] = $this->mergePictures(
                $groups[$key]['spreadsheet_images'],
                $this->pictures($record, '/^image_(\d+)$/')
            );

            $option = trim((string) ($record['option_name'] ?? ''));
            if ($option !== '' || trim((string) ($record['variant_barcode'] ?? '')) !== '') {
                $groups[$key]['has_variants'] = true;
                $groups[$key]['variants'][] = [
                    'option_name' => $option !== '' ? $option : null,
                    'name_ar' => $record['option_name_ar'] ?? null,
                    'sku' => $record['variant_sku'] ?? null,
                    'barcode' => $record['variant_barcode'] ?? null,
                    'price' => $record['price'] ?? null,
                    'cost' => $record['cost'] ?? null,
                    'compare_at_price' => $record['compare_at_price'] ?? null,
                    'stock' => $record['stock'] ?? null,
                    'show_first' => $this->truthy($record['show_first'] ?? ''),
                    'is_active' => ($record['variant_active'] ?? '') === '' ? true : $this->truthy($record['variant_active']),
                    'spreadsheet_images' => $this->pictures($record, '/^variant_image_(\d+)$/'),
                ];
            }
        }

        $version = $records[0]['schema_version'] ?? ProductPayloadNormalizer::SCHEMA;

        return [
            'schema_version' => is_string($version) && $version !== '' ? $version : ProductPayloadNormalizer::SCHEMA,
            'products' => array_values($groups),
        ];
    }

    /**
     * @param  iterable<int, mixed>  $images
     * @return list<string>
     */
    protected function galleryPaths(iterable $images, ?string $fallback = null): array
    {
        $paths = [];
        foreach ($images as $image) {
            $path = is_object($image) ? ($image->path ?? null) : null;
            if (! is_string($path) || $path === '' || in_array($path, $paths, true)) {
                continue;
            }
            $paths[] = $path;
        }

        if ($paths === [] && is_string($fallback) && $fallback !== '') {
            $paths[] = $fallback;
        }

        return array_slice($paths, 0, self::IMAGE_SLOTS);
    }

    /**
     * @param  list<array{row: int, column: int, bytes: string, extension: string}>  $images
     * @param  list<string>  $paths
     */
    protected function placeImages(array &$images, int $dataIndex, string $columnPrefix, array $paths): void
    {
        foreach (array_values($paths) as $offset => $path) {
            $column = array_search($columnPrefix.($offset + 1), self::HEADERS, true);
            if ($column === false) {
                continue;
            }
            $file = $this->readStoredImage($path);
            if ($file === null) {
                continue;
            }
            $images[] = [
                'row' => $dataIndex,
                'column' => $column,
                'bytes' => $file['bytes'],
                'extension' => $file['extension'],
            ];
        }
    }

    /**
     * @return array{bytes: string, extension: string}|null
     */
    protected function readStoredImage(string $path): ?array
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return null;
        }

        if (! Storage::disk('public')->exists($path)) {
            return null;
        }

        $bytes = Storage::disk('public')->get($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $detected = @getimagesizefromstring($bytes);
        $mime = is_array($detected) ? ($detected['mime'] ?? null) : null;
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => null,
        };

        if ($extension === null) {
            return null;
        }

        return ['bytes' => $bytes, 'extension' => $extension];
    }

    /**
     * @param  list<array{row: int, column: int, bytes: string, extension: string}>  $images
     */
    protected function drawingXml(array $images): string
    {
        $body = '';
        foreach (array_values($images) as $index => $image) {
            $id = $index + 2;
            $col = (int) $image['column'];
            $row = (int) $image['row'] + 1;
            $cx = 1143000;
            $cy = 1280160;
            $body .= '<xdr:oneCellAnchor>'
                .'<xdr:from><xdr:col>'.$col.'</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>'.$row.'</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
                .'<xdr:ext cx="'.$cx.'" cy="'.$cy.'"/>'
                .'<xdr:pic>'
                .'<xdr:nvPicPr><xdr:cNvPr id="'.$id.'" name="Picture '.$id.'"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
                .'<xdr:blipFill><a:blip r:embed="rId'.($index + 1).'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                .'<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
                .'</xdr:pic><xdr:clientData/>'
                .'</xdr:oneCellAnchor>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .$body
            .'</xdr:wsDr>';
    }

    protected function sheetDrawingRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  list<array{row: int, column: int, bytes: string, extension: string}>  $images
     */
    protected function drawingRels(array $images): string
    {
        $body = '';
        foreach (array_values($images) as $index => $image) {
            $extension = $this->imageExtension((string) ($image['extension'] ?? 'jpg'));
            $body .= '<Relationship Id="rId'.($index + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image'.($index + 1).'.'.$extension.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$body
            .'</Relationships>';
    }

    protected function imageExtension(string $extension): string
    {
        $extension = strtolower($extension);

        return in_array($extension, ['jpg', 'png', 'gif', 'webp'], true) ? $extension : 'jpg';
    }

    /**
     * @return list<string>
     */
    protected function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $doc = simplexml_load_string($xml);
        if ($doc === false) {
            return [];
        }

        $strings = [];
        foreach ($doc->si as $item) {
            if (isset($item->t)) {
                $strings[] = (string) $item->t;

                continue;
            }

            $text = '';
            foreach ($item->r as $run) {
                $text .= (string) $run->t;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    /**
     * @param  list<string>  $shared
     */
    protected function cellText(\SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) $cell['t'];
        if ($type === 's') {
            return trim($shared[(int) $cell->v] ?? '');
        }

        if ($type === 'inlineStr' || isset($cell->is)) {
            $text = isset($cell->is->t) ? (string) $cell->is->t : '';
            foreach ($cell->is->r ?? [] as $run) {
                $text .= (string) $run->t;
            }

            return trim($text);
        }

        return trim((string) ($cell->v ?? ''));
    }

    /**
     * Pictures anchored to worksheet cells, keyed by the 0-based sheet row.
     *
     * @return array<int, list<array{column_index: int, bytes: string, extension: string}>>
     */
    protected function embeddedImages(ZipArchive $zip): array
    {
        $rels = $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
        if (! is_string($rels) || $rels === '') {
            return [];
        }

        $relsXml = simplexml_load_string($rels);
        if ($relsXml === false) {
            return [];
        }

        $drawingPath = null;
        foreach ($relsXml->Relationship as $relationship) {
            if (str_ends_with((string) $relationship['Type'], '/drawing')) {
                $drawingPath = $this->zipPath('xl/worksheets', (string) $relationship['Target']);
                break;
            }
        }

        if ($drawingPath === null) {
            return [];
        }

        $drawing = $zip->getFromName($drawingPath);
        if (! is_string($drawing) || $drawing === '') {
            return [];
        }

        $media = $this->relationshipTargets(
            $zip,
            dirname($drawingPath).'/_rels/'.basename($drawingPath).'.rels'
        );
        $xml = simplexml_load_string($drawing);
        if ($xml === false) {
            return [];
        }

        $xml->registerXPathNamespace('xdr', 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing');
        $xml->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $anchors = $xml->xpath('//xdr:oneCellAnchor|//xdr:twoCellAnchor') ?: [];
        $byRow = [];

        foreach ($anchors as $anchor) {
            $anchor->registerXPathNamespace('xdr', 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing');
            $anchor->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            $from = $anchor->xpath('xdr:from');
            $blip = $anchor->xpath('.//a:blip');
            if ($from === false || $blip === false || ! isset($from[0], $blip[0])) {
                continue;
            }

            $embed = (string) $blip[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['embed'];
            if ($embed === '' || ! isset($media[$embed])) {
                continue;
            }

            $bytes = $zip->getFromName($media[$embed]);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 12 * 1024 * 1024) {
                continue;
            }

            $position = $from[0]->children('http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing');
            $byRow[(int) ($position->row ?? $from[0]->row)][] = [
                'column_index' => (int) ($position->col ?? $from[0]->col),
                'bytes' => $bytes,
                'extension' => $this->imageExtension(pathinfo($media[$embed], PATHINFO_EXTENSION)),
            ];
        }

        return $byRow;
    }

    /**
     * @return array<string, string>
     */
    protected function relationshipTargets(ZipArchive $zip, string $relsPath): array
    {
        $relsPath = str_replace('\\', '/', $relsPath);
        $xml = $zip->getFromName($relsPath);
        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $doc = simplexml_load_string($xml);
        if ($doc === false) {
            return [];
        }

        $baseDir = dirname($relsPath);
        $baseDir = str_ends_with($baseDir, '/_rels') ? dirname($baseDir) : $baseDir;
        $map = [];
        foreach ($doc->Relationship as $relationship) {
            $map[(string) $relationship['Id']] = $this->zipPath($baseDir, (string) $relationship['Target']);
        }

        return $map;
    }

    protected function zipPath(string $baseDir, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }

        $parts = explode('/', trim(str_replace('\\', '/', $baseDir), '/'));
        foreach (explode('/', $target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array{bytes: string, extension: string}>
     */
    protected function pictures(array $record, string $pattern): array
    {
        $grouped = [];
        foreach ($record['_images'] ?? [] as $image) {
            if (! is_array($image) || ! is_string($image['bytes'] ?? null) || $image['bytes'] === '') {
                continue;
            }
            $column = (string) ($image['column'] ?? '');
            if (! preg_match($pattern, $column, $matches)) {
                continue;
            }
            $grouped[(int) $matches[1]][] = [
                'bytes' => $image['bytes'],
                'extension' => $this->imageExtension((string) ($image['extension'] ?? 'jpg')),
            ];
        }

        ksort($grouped);
        $flat = [];
        foreach ($grouped as $images) {
            foreach ($images as $image) {
                $flat[] = $image;
            }
        }

        return $flat;
    }

    /**
     * @param  list<array{bytes: string, extension: string}>  $existing
     * @param  list<array{bytes: string, extension: string}>  $incoming
     * @return list<array{bytes: string, extension: string}>
     */
    protected function mergePictures(array $existing, array $incoming): array
    {
        $seen = [];
        foreach ($existing as $image) {
            $seen[hash('sha256', $image['bytes'])] = true;
        }
        foreach ($incoming as $image) {
            $hash = hash('sha256', $image['bytes']);
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $existing[] = $image;
        }

        return $existing;
    }

    protected function number(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return number_format((float) $value, 2, '.', '');
    }

    protected function guard(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    protected function unguard(string $value): string
    {
        if (str_starts_with($value, "'") && preg_match('/^[=+\-@\t\r]/', substr($value, 1)) === 1) {
            return substr($value, 1);
        }

        return $value;
    }

    protected function truthy(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true);
    }

    protected function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    protected function columnLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }

    protected function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index - 1;
    }
}

<?php

namespace App\Services\Madad\KeyFacts;

/** The number words of one language, folded. */
final class Words
{
    /** @var array<string, int|float> */
    public array $value = [];

    /** @var array<string, true> */
    public array $hundred = [];

    /** @var array<string, int|float> */
    public array $hundreds = [];

    /** @var array<string, int|float> */
    public array $scale = [];

    /** @var array<string, int|float> */
    public array $dual = [];

    /** @var array<string, true> */
    public array $weak = [];

    /** @var array<string, true> */
    public array $and = [];

    /** @var array<string, true> */
    public array $point = [];

    /** @var array<string, int|float> */
    public array $partAfter = [];

    /** @var array<string, true> */
    public array $less = [];

    /** @var array<string, int|float> */
    public array $prefixPart = [];

    /** @var array<string, true> */
    public array $half = [];

    /** @var array<string, true> */
    public array $quarter = [];

    public Phrases $skip;

    /** @param  array<string, mixed>  $data */
    public function __construct(public readonly string $lang, array $data)
    {
        $src = $data['numbers'][$lang];
        $map = fn (array $table): array => $this->map($table);
        $set = fn (array $list): array => $this->set($list);
        $this->value = $map($src['value']);
        $this->hundred = $set($src['hundred']);
        $this->hundreds = $map($src['hundreds']);
        $this->scale = $map($src['scale']);
        $this->dual = $map($src['dual_scale']);
        $this->weak = $set($src['weak']);
        $this->and = $set($src['and']);
        $this->point = $set($src['point']);
        $this->partAfter = $map($src['part_after'] ?? []);
        $this->less = $set($src['part_less'] ?? []);
        $this->prefixPart = $map($src['prefix_part'] ?? []);
        $this->half = $set($src['half']);
        $this->quarter = $set($src['quarter']);
        $this->skip = new Phrases(array_fill_keys(array_map('strval', $src['skip_phrases']), true), $lang, $data['not_in']);
    }

    /**
     * @param  array<int|string, mixed>  $table
     * @return array<string, mixed>
     */
    private function map(array $table): array
    {
        $out = [];
        foreach ($table as $word => $value) {
            $out[Text::fold((string) $word, $this->lang)] = $value;
        }

        return $out;
    }

    /**
     * @param  list<int|string>  $list
     * @return array<string, true>
     */
    private function set(array $list): array
    {
        $out = [];
        foreach ($list as $word) {
            $out[Text::fold((string) $word, $this->lang)] = true;
        }

        return $out;
    }
}

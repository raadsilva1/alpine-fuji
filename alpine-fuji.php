#!/usr/bin/env php
<?php declare(strict_types=1);
namespace AlpineFuji;

function cut(string $s, int $start, ?int $len = null): string {
    return function_exists('mb_substr') ? mb_substr($s, $start, $len) : substr($s, $start, $len);
}

final class Config {
    private static string $path = '';
    private static array $data = [];
    private static array $defaults = [
        'dirs' => [], 'mode' => 'fill', 'history' => [],
        'last' => '', 'interval' => 5, 'max_history' => 50
    ];

    static function init(): void {
        $home = getenv('HOME') ?: '/root';
        $dir = "$home/.config/alpine-fuji";
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        self::$path = "$dir/config.json";
        self::load();
    }

    static function load(): void {
        self::$data = is_file(self::$path)
            ? json_decode(file_get_contents(self::$path), true) ?? self::$defaults
            : self::$defaults;
        self::$data = array_merge(self::$defaults, self::$data);
    }

    static function save(): void {
        file_put_contents(self::$path, json_encode(self::$data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    static function get(string $k): mixed { return self::$data[$k] ?? self::$defaults[$k] ?? null; }
    static function set(string $k, mixed $v): void { self::$data[$k] = $v; self::save(); }

    static function addDir(string $d): void {
        $dirs = self::get('dirs');
        if (!in_array($d, $dirs)) { $dirs[] = $d; self::set('dirs', $dirs); }
    }

    static function removeDir(string $d): void {
        self::set('dirs', array_values(array_filter(self::get('dirs'), fn($x) => $x !== $d)));
    }

    static function addHistory(string $f): void {
        $h = self::get('history');
        $h = array_filter($h, fn($x) => $x !== $f);
        array_unshift($h, $f);
        self::set('history', array_slice($h, 0, self::get('max_history')));
        self::set('last', $f);
    }
}

final class UI {
    static int $w = 80, $h = 24;
    private static string $buf = '';

    static function init(): void {
        system('stty -icanon -echo');
        echo "\e[?25l\e[?1049h";
        self::size();
        pcntl_signal(SIGWINCH, fn() => self::size());
        pcntl_signal(SIGINT, fn() => App::quit());
        pcntl_signal(SIGTERM, fn() => App::quit());
    }

    static function size(): void {
        if (preg_match('/rows (\d+); columns (\d+)/', exec('stty -a 2>/dev/null') ?: '', $m)) {
            self::$h = (int)$m[1]; self::$w = (int)$m[2];
        } elseif (preg_match('/(\d+) (\d+)/', exec('stty size 2>/dev/null') ?: '', $m)) {
            self::$h = (int)$m[1]; self::$w = (int)$m[2];
        } else {
            self::$w = (int)(getenv('COLUMNS') ?: 80);
            self::$h = (int)(getenv('LINES') ?: 24);
        }
    }

    static function cleanup(): void {
        echo "\e[?25h\e[?1049l";
        system('stty sane');
    }

    static function flush(): void { echo self::$buf; self::$buf = ''; }
    static function w(string $s): void { self::$buf .= $s; }
    static function clear(): void { self::w("\e[2J\e[H"); }
    static function pos(int $y, int $x): void { self::w("\e[{$y};{$x}H"); }
    static function fg(int $c): string { return "\e[38;5;{$c}m"; }
    static function bg(int $c): string { return "\e[48;5;{$c}m"; }
    static function rst(): string { return "\e[0m"; }

    static function box(int $y, int $x, int $h, int $w, int $fg = 252, int $bg = 236, string $title = ''): void {
        $tl = '╭'; $tr = '╮'; $bl = '╰'; $br = '╯'; $hz = '─'; $vt = '│';
        $c = self::fg($fg) . self::bg($bg);
        self::pos($y, $x);
        self::w($c . $tl . str_repeat($hz, $w - 2) . $tr);
        if ($title) { self::pos($y, $x + 2); self::w(self::fg(219) . " $title " . $c); }
        for ($i = 1; $i < $h - 1; $i++) {
            self::pos($y + $i, $x);
            self::w($c . $vt . str_repeat(' ', $w - 2) . $vt);
        }
        self::pos($y + $h - 1, $x);
        self::w($c . $bl . str_repeat($hz, $w - 2) . $br . self::rst());
    }

    static function text(int $y, int $x, string $s, int $fg = 252, int $bg = 236, int $maxW = 0): void {
        self::pos($y, $x);
        $s = $maxW > 0 ? cut($s, 0, $maxW) : $s;
        self::w(self::fg($fg) . self::bg($bg) . $s . self::rst());
    }

    static function progress(int $y, int $x, int $w, float $pct, int $fg = 75, int $bg = 238): void {
        $filled = (int)($pct * $w);
        self::pos($y, $x);
        self::w(self::bg($fg) . str_repeat(' ', $filled) . self::bg($bg) . str_repeat(' ', $w - $filled) . self::rst());
    }

    static function input(): ?string {
        $r = [STDIN]; $w = $e = [];
        if (stream_select($r, $w, $e, 0, 50000) > 0) {
            $c = fread(STDIN, 16);
            return match($c) {
                "\e[A", 'k' => 'up', "\e[B", 'j' => 'down', "\e[C", 'l' => 'right', "\e[D", 'h' => 'left',
                "\n", "\r" => 'enter', 'q', "\e" => 'quit', ' ' => 'space', 'a' => 'add', 'd' => 'del',
                'm' => 'mode', 's' => 'slide', 'r' => 'rand', '/' => 'search', 'c' => 'clear',
                'H' => 'hist', 'g' => 'top', 'G' => 'bottom', default => $c
            };
        }
        return null;
    }

    static function prompt(string $msg, string $default = ''): string {
        $y = self::$h - 2; $x = 2; $w = self::$w - 4;
        self::box($y - 1, $x, 3, $w, 252, 238, $msg);
        self::pos($y, $x + 2);
        echo self::fg(255) . self::bg(238);
        system('stty icanon echo');
        echo "\e[?25h";
        $in = trim(fgets(STDIN) ?: $default);
        echo "\e[?25l";
        system('stty -icanon -echo');
        return $in;
    }

    static function status(string $s, int $fg = 250): void {
        self::pos(self::$h, 1);
        self::w(self::fg($fg) . self::bg(234) . str_pad(" $s", self::$w) . self::rst());
    }
}

final class Scanner {
    private static array $cache = [];
    private static array $sigs = [
        'png' => "\x89PNG\r\n\x1a\n",
        'jpg' => "\xFF\xD8\xFF",
        'jpeg' => "\xFF\xD8\xFF"
    ];

    static function scan(array $dirs, bool $refresh = false): array {
        $key = md5(implode('|', $dirs));
        if (!$refresh && isset(self::$cache[$key])) return self::$cache[$key];
        $files = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) continue;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $f) {
                if ($f->isFile() && self::valid($f->getPathname())) {
                    $files[] = $f->getPathname();
                }
            }
        }
        sort($files, SORT_NATURAL | SORT_FLAG_CASE);
        return self::$cache[$key] = $files;
    }

    static function valid(string $path): bool {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!isset(self::$sigs[$ext])) return false;
        $fh = @fopen($path, 'rb');
        if (!$fh) return false;
        $head = fread($fh, 8);
        fclose($fh);
        $sig = self::$sigs[$ext];
        return str_starts_with($head, $sig);
    }

    static function info(string $path): array {
        $size = @filesize($path) ?: 0;
        $dims = @getimagesize($path);
        return [
            'size' => $size,
            'w' => $dims[0] ?? 0,
            'h' => $dims[1] ?? 0,
            'human' => self::human($size)
        ];
    }

    static function human(int $b): string {
        $u = ['B', 'K', 'M', 'G'];
        $i = 0;
        while ($b >= 1024 && $i < 3) { $b /= 1024; $i++; }
        return round($b, 1) . $u[$i];
    }
}

final class Feh {
    private static array $modes = ['fill', 'scale', 'center', 'tile', 'max'];

    static function modes(): array { return self::$modes; }

    static function set(string $path, string $mode = 'fill'): bool {
        if (!is_file($path) || !in_array($mode, self::$modes)) return false;
        $m = escapeshellarg("--bg-$mode");
        $p = escapeshellarg($path);
        exec("feh $m $p 2>/dev/null", $o, $r);
        if ($r === 0) Config::addHistory($path);
        return $r === 0;
    }

    static function available(): bool {
        exec('which feh 2>/dev/null', $o, $r);
        return $r === 0;
    }
}

final class App {
    private static bool $run = true;
    private static int $sel = 0, $scroll = 0, $view = 0;
    private static array $files = [], $filtered = [];
    private static string $filter = '', $status = '', $slideFile = '';
    private static int $slideIdx = 0, $slideTick = 0;
    private static bool $sliding = false;

    static function run(): void {
        if (!Feh::available()) { echo "Error: feh not found\n"; exit(1); }
        Config::init();
        UI::init();
        register_shutdown_function(fn() => UI::cleanup());
        self::refresh();
        while (self::$run) {
            pcntl_signal_dispatch();
            self::render();
            UI::flush();
            $k = UI::input();
            if ($k) self::handle($k);
            if (self::$sliding) self::tickSlide();
            usleep(10000);
        }
    }

    static function quit(): void { self::$run = false; }

    private static function refresh(): void {
        self::$files = Scanner::scan(Config::get('dirs'));
        self::applyFilter();
    }

    private static function applyFilter(): void {
        self::$filtered = self::$filter
            ? array_values(array_filter(self::$files, fn($f) => stripos(basename($f), self::$filter) !== false))
            : self::$files;
        self::$sel = min(self::$sel, max(0, count(self::$filtered) - 1));
    }

    private static function handle(string $k): void {
        $cnt = count(self::$filtered);
        match(self::$view) {
            0 => match($k) {
                'up' => self::$sel = max(0, self::$sel - 1),
                'down' => self::$sel = min($cnt - 1, self::$sel + 1),
                'top' => self::$sel = 0,
                'bottom' => self::$sel = max(0, $cnt - 1),
                'enter' => self::setWall(),
                'quit' => self::$run = false,
                'add' => self::addDir(),
                'del' => self::$view = 2,
                'mode' => self::$view = 1,
                'slide' => self::toggleSlide(),
                'rand' => self::setRandom(),
                'search' => self::doSearch(),
                'clear' => self::clearFilter(),
                'hist' => self::$view = 3,
                default => null
            },
            1 => match($k) {
                'up' => null,
                'down' => null,
                'enter' => self::pickMode(),
                'quit' => self::$view = 0,
                default => self::modeKey($k)
            },
            2 => match($k) {
                'up' => self::$sel = max(0, self::$sel - 1),
                'down' => self::$sel = min(count(Config::get('dirs')) - 1, self::$sel + 1),
                'enter', 'd' => self::removeDir(),
                'quit' => self::resetView(),
                'add', 'a' => self::addDir(),
                default => null
            },
            3 => match($k) {
                'up' => self::$sel = max(0, self::$sel - 1),
                'down' => self::$sel = min(count(Config::get('history')) - 1, self::$sel + 1),
                'enter' => self::setFromHistory(),
                'quit' => self::resetView(),
                default => null
            },
            default => null
        };
    }

    private static function modeKey(string $k): void {
        $modes = Feh::modes();
        $idx = array_search($k[0] ?? '', array_map(fn($m) => $m[0], $modes));
        if ($idx !== false) { Config::set('mode', $modes[$idx]); self::$status = "Mode: {$modes[$idx]}"; self::$view = 0; }
    }

    private static function pickMode(): void {
        $modes = Feh::modes();
        $cur = array_search(Config::get('mode'), $modes);
        $new = $modes[($cur + 1) % count($modes)];
        Config::set('mode', $new);
        self::$status = "Mode: $new";
    }

    private static function resetView(): void {
        self::$view = 0;
        self::$sel = 0;
        self::refresh();
    }

    private static function setWall(): void {
        if (empty(self::$filtered)) return;
        $f = self::$filtered[self::$sel];
        if (Feh::set($f, Config::get('mode'))) {
            self::$status = "Set: " . basename($f);
        } else {
            self::$status = "Failed to set wallpaper";
        }
    }

    private static function setRandom(): void {
        if (empty(self::$filtered)) return;
        $f = self::$filtered[array_rand(self::$filtered)];
        if (Feh::set($f, Config::get('mode'))) {
            self::$status = "Random: " . basename($f);
        }
    }

    private static function addDir(): void {
        $d = UI::prompt("Add directory:", getenv('HOME') ?: '/');
        if ($d && is_dir($d)) {
            Config::addDir(realpath($d));
            self::$status = "Added: $d";
            self::refresh();
        } elseif ($d) {
            self::$status = "Invalid directory";
        }
        self::$view = 0;
    }

    private static function removeDir(): void {
        $dirs = Config::get('dirs');
        if (isset($dirs[self::$sel])) {
            $d = $dirs[self::$sel];
            Config::removeDir($d);
            self::$status = "Removed: $d";
            self::$sel = max(0, self::$sel - 1);
        }
        if (empty(Config::get('dirs'))) self::resetView();
    }

    private static function doSearch(): void {
        self::$filter = UI::prompt("Filter:", self::$filter);
        self::applyFilter();
        self::$status = self::$filter ? "Filter: " . self::$filter : "Filter cleared";
    }

    private static function clearFilter(): void {
        self::$filter = '';
        self::applyFilter();
        self::$status = "Filter cleared";
    }

    private static function setFromHistory(): void {
        $h = Config::get('history');
        if (isset($h[self::$sel]) && is_file($h[self::$sel])) {
            Feh::set($h[self::$sel], Config::get('mode'));
            self::$status = "Set: " . basename($h[self::$sel]);
        }
        self::$view = 0;
        self::$sel = 0;
        self::refresh();
    }

    private static function toggleSlide(): void {
        self::$sliding = !self::$sliding;
        self::$slideTick = 0;
        self::$slideIdx = self::$sel;
        self::$status = self::$sliding ? "Slideshow ON ({interval}s)" : "Slideshow OFF";
        self::$status = str_replace('{interval}', (string)Config::get('interval'), self::$status);
        if (self::$sliding && !empty(self::$filtered)) {
            self::setSlideWall();
        }
    }

    private static function tickSlide(): void {
        self::$slideTick++;
        $interval = Config::get('interval') * 100;
        if (self::$slideTick >= $interval) {
            self::$slideTick = 0;
            self::$slideIdx = (self::$slideIdx + 1) % count(self::$filtered);
            self::setSlideWall();
        }
    }

    private static function setSlideWall(): void {
        if (empty(self::$filtered)) return;
        $f = self::$filtered[self::$slideIdx];
        self::$slideFile = $f;
        Feh::set($f, Config::get('mode'));
        self::$status = "Slide: " . basename($f);
    }

    private static function render(): void {
        UI::clear();
        $w = UI::$w; $h = UI::$h;

        UI::box(1, 1, $h - 1, $w, 252, 234, " alpine-fuji ");

        match(self::$view) {
            0 => self::renderBrowser($h, $w),
            1 => self::renderModes($h, $w),
            2 => self::renderDirs($h, $w),
            3 => self::renderHistory($h, $w),
            default => null
        };

        $help = match(self::$view) {
            0 => "j/k:Nav Enter:Set a:Add d:Dirs m:Mode s:Slide r:Rand /:Search H:History q:Quit",
            1 => "f:fill s:scale c:center t:tile m:max Enter:Cycle Esc:Back",
            2 => "j/k:Nav a:Add d:Del Esc:Back",
            3 => "j/k:Nav Enter:Set Esc:Back",
            default => ""
        };
        UI::text($h - 1, 3, $help, 245, 234, $w - 4);
        UI::status(self::$status ?: "Ready", self::$status ? 156 : 245);
    }

    private static function renderBrowser(int $h, int $w): void {
        $files = self::$filtered;
        $cnt = count($files);
        $listH = $h - 7;
        $infoW = min(40, (int)($w * 0.35));
        $listW = $w - $infoW - 5;

        if (self::$sel < self::$scroll) self::$scroll = self::$sel;
        if (self::$sel >= self::$scroll + $listH) self::$scroll = self::$sel - $listH + 1;

        UI::text(2, 3, sprintf("Images: %d | Mode: %s | Filter: %s",
            $cnt, Config::get('mode'), self::$filter ?: '-'), 75, 234);

        if ($cnt > 0) {
            $pct = $cnt > 1 ? self::$sel / ($cnt - 1) : 0;
            UI::progress(2, $w - 22, 20, $pct, 69, 238);
        }

        for ($i = 0; $i < $listH && ($i + self::$scroll) < $cnt; $i++) {
            $idx = $i + self::$scroll;
            $f = $files[$idx];
            $sel = $idx === self::$sel;
            $name = basename($f);
            $fg = $sel ? 234 : 252;
            $bg = $sel ? 75 : 234;
            $pre = $sel ? '▶ ' : '  ';
            UI::text(4 + $i, 3, $pre . str_pad(cut($name, 0, $listW - 4), $listW - 2), $fg, $bg);
        }

        if ($cnt > 0 && isset($files[self::$sel])) {
            $f = $files[self::$sel];
            $info = Scanner::info($f);
            $infoX = $w - $infoW - 1;
            UI::box(3, $infoX, 8, $infoW, 252, 238, "Info");
            UI::text(4, $infoX + 2, "Name:", 245, 238);
            UI::text(4, $infoX + 8, cut(basename($f), 0, $infoW - 10), 255, 238);
            UI::text(5, $infoX + 2, "Size:", 245, 238);
            UI::text(5, $infoX + 8, $info['human'], 156, 238);
            UI::text(6, $infoX + 2, "Dims:", 245, 238);
            UI::text(6, $infoX + 8, "{$info['w']}x{$info['h']}", 156, 238);
            UI::text(7, $infoX + 2, "Path:", 245, 238);
            UI::text(8, $infoX + 2, cut(dirname($f), 0, $infoW - 4), 241, 238);

            if (self::$sliding) {
                UI::text(10, $infoX + 2, "▶ SLIDESHOW", 203, 238);
            }
        }

        if ($cnt === 0) {
            UI::text(6, 5, "No images found. Press 'a' to add directories.", 245, 234);
        }
    }

    private static function renderModes(int $h, int $w): void {
        $modes = Feh::modes();
        $cur = Config::get('mode');
        UI::box(4, (int)($w / 2) - 15, count($modes) + 4, 30, 252, 238, "Select Mode");
        foreach ($modes as $i => $m) {
            $sel = $m === $cur;
            $fg = $sel ? 234 : 252;
            $bg = $sel ? 156 : 238;
            $mark = $sel ? '● ' : '○ ';
            $key = strtoupper($m[0]);
            UI::text(6 + $i, (int)($w / 2) - 12, "$mark[$key] $m", $fg, $bg, 24);
        }
    }

    private static function renderDirs(int $h, int $w): void {
        $dirs = Config::get('dirs');
        UI::box(3, 3, min($h - 6, count($dirs) + 4), $w - 6, 252, 238, "Manage Directories");
        if (empty($dirs)) {
            UI::text(5, 5, "No directories. Press 'a' to add.", 245, 238);
            return;
        }
        foreach ($dirs as $i => $d) {
            $sel = $i === self::$sel;
            $fg = $sel ? 234 : 252;
            $bg = $sel ? 203 : 238;
            UI::text(5 + $i, 5, ($sel ? '▶ ' : '  ') . cut($d, 0, $w - 12), $fg, $bg);
        }
    }

    private static function renderHistory(int $h, int $w): void {
        $hist = Config::get('history');
        $listH = min($h - 6, count($hist) + 2);
        UI::box(3, 3, $listH + 2, $w - 6, 252, 238, "History");
        if (empty($hist)) {
            UI::text(5, 5, "No history yet.", 245, 238);
            return;
        }
        for ($i = 0; $i < $listH && $i < count($hist); $i++) {
            $f = $hist[$i];
            $sel = $i === self::$sel;
            $fg = $sel ? 234 : (is_file($f) ? 252 : 241);
            $bg = $sel ? 75 : 238;
            $name = basename($f);
            UI::text(5 + $i, 5, ($sel ? '▶ ' : '  ') . cut($name, 0, $w - 12), $fg, $bg);
        }
    }
}

App::run();

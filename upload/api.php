<?php
/* Uploads API. Every call is a POST from the upload page.
   Gallery: ?action=login|logout|list|upload|update|move|delete
   Website slots ("spots"): ?action=spots|spot_set|spot_caption|spot_reset
   Instagram: ?action=ig_status|ig_connect|ig_refresh|ig_disconnect
   Highlights: ?action=hl_list|hl_create|hl_rename|hl_move|hl_delete|hl_add|hl_remove|hl_item_move|hl_cover|hl_cover_reset */
declare(strict_types=1);
require __DIR__ . '/insta-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

function reply(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new UserError('Use the upload page.', 405);
    require_same_origin();
    if (!is_configured()) throw new UserError('Uploads are not set up yet: no password has been set.', 503);

    // A request bigger than post_max_size arrives with $_POST and $_FILES empty.
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > server_limit()) {
        throw new UserError('That file is bigger than the server allows (' . round(server_limit() / 1048576) . ' MB).', 413);
    }

    $action = (string) ($_GET['action'] ?? '');

    if ($action === 'login') {
        $wait = login_wait();
        if ($wait > 0) throw new UserError('Too many wrong passwords. Try again in ' . ceil($wait / 60) . ' minutes.', 429);
        $ok = password_verify((string) ($_POST['password'] ?? ''), (string) config()['password_hash']);
        note_login($ok);
        if (!$ok) {
            usleep(600000);
            throw new UserError('That password is not right.', 401);
        }
        log_in();
        reply(['ok' => true]);
    }

    if ($action === 'logout') {
        log_out();
        reply(['ok' => true]);
    }

    if (!is_logged_in()) throw new UserError('Please log in again.', 401);

    $id = (string) ($_POST['id'] ?? '');

    switch ($action) {
        case 'list':
            reply(['items' => array_map('admin_item', all_items()), 'limit' => server_limit()]);

        case 'upload':
            $kind = (string) ($_POST['kind'] ?? '');
            $cat = clean_cat((string) ($_POST['cat'] ?? ''));
            $caption = clean_caption((string) ($_POST['caption'] ?? ''));
            ensure_dirs();
            $nid = new_id();
            try {
                if ($kind === 'image') {
                    $file = uploaded('file');
                    if (filesize($file) > MAX_IMAGE_BYTES) throw new UserError('Photos can be up to 30 MB.', 413);
                    [$widths, $w, $h] = encode_widths(load_image($file), $nid, '', IMAGE_WIDTHS);
                } elseif ($kind === 'video') {
                    $file = uploaded('file');
                    if (filesize($file) > MAX_VIDEO_BYTES) throw new UserError('Videos can be up to 120 MB after compression.', 413);
                    if (!is_mp4($file)) throw new UserError('That video is not an MP4 file.');
                    if (!move_uploaded_file($file, files_dir() . "/$nid.mp4")) throw new RuntimeException('Cannot store video');
                    $poster = uploaded('poster', false);
                    if ($poster) {
                        [$widths, $w, $h] = encode_widths(load_image($poster), $nid, '-poster', POSTER_WIDTHS);
                    } else {
                        $widths = [];
                        $w = max(1, min(8000, (int) ($_POST['w'] ?? 16)));
                        $h = max(1, min(8000, (int) ($_POST['h'] ?? 9)));
                    }
                } else {
                    throw new UserError('Unknown upload type.');
                }
            } catch (Throwable $e) {
                delete_files($nid);
                throw $e;
            }
            $item = ['id' => $nid, 'type' => $kind, 'cat' => $cat, 'caption' => $caption, 'w' => $w, 'h' => $h,
                     'widths' => $widths, 'hidden' => false, 'added' => date('c')];
            change_items(function (array &$items) use ($item) { array_unshift($items, $item); });
            reply(['item' => admin_item($item)]);

        case 'update':
            $item = change_items(function (array &$items) use ($id) {
                foreach ($items as &$it) {
                    if ($it['id'] !== $id) continue;
                    if (isset($_POST['cat'])) $it['cat'] = clean_cat((string) $_POST['cat']);
                    if (isset($_POST['caption'])) $it['caption'] = clean_caption((string) $_POST['caption']);
                    if (isset($_POST['hidden'])) $it['hidden'] = $_POST['hidden'] === '1';
                    return $it;
                }
                throw new UserError('That item no longer exists. Refresh the page.', 404);
            });
            reply(['item' => admin_item($item)]);

        case 'move':
            $up = ($_POST['dir'] ?? '') === 'up';
            change_items(function (array &$items) use ($id, $up) {
                $i = array_search($id, array_column($items, 'id'), true);
                if ($i === false) throw new UserError('That item no longer exists. Refresh the page.', 404);
                $j = $up ? $i - 1 : $i + 1;
                if ($j < 0 || $j >= count($items)) return;
                [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
            });
            reply(['items' => array_map('admin_item', all_items())]);

        case 'delete':
            change_items(function (array &$items) use ($id) {
                $before = count($items);
                $items = array_values(array_filter($items, fn ($it) => $it['id'] !== $id));
                if (count($items) === $before) throw new UserError('That item no longer exists. Refresh the page.', 404);
            });
            delete_files($id);
            reply(['ok' => true]);

        case 'spots':
            reply(['spots' => spot_list(), 'limit' => server_limit()]);

        case 'spot_set':
        case 'spot_caption':
        case 'spot_reset':
            $sid = (string) ($_POST['spot'] ?? '');
            $m = spot_manifest()[$sid] ?? null;
            if (!$m) throw new UserError('That place on the website no longer exists. Refresh the page.', 404);
            $new = null;
            if ($action === 'spot_set') {
                $stem = $sid . '-' . bin2hex(random_bytes(4));
                try {
                    $new = store_spot($m, (string) ($_POST['kind'] ?? ''), $stem);
                } catch (Throwable $e) {
                    delete_spot_files($stem);
                    throw $e;
                }
                $new += ['caption' => clean_caption((string) ($_POST['caption'] ?? '')), 'updated' => date('c')];
            }
            try {
                [$old, $now] = change_spots(function (array &$spots) use ($action, $sid, $new) {
                    $old = $spots[$sid] ?? null;
                    if ($action === 'spot_set') {
                        $spots[$sid] = $new;
                    } elseif ($action === 'spot_caption') {
                        if (!$old) throw new UserError('Replace the photo or video first, then add a caption.');
                        $spots[$sid]['caption'] = clean_caption((string) ($_POST['caption'] ?? ''));
                        return [null, $spots[$sid]];
                    } else {
                        unset($spots[$sid]);
                    }
                    return [$old, $spots[$sid] ?? null];
                });
            } catch (Throwable $e) {
                if ($new) delete_spot_files($new['stem']);
                throw $e;
            }
            if ($old) delete_spot_files($old['stem']);
            reply(['spot' => admin_spot($m, $now)]);

        case 'ig_status':
            reply(['instagram' => ig_status()]);

        case 'ig_connect':
            reply(['instagram' => ig_connect((string) ($_POST['token'] ?? ''))]);

        case 'ig_refresh':
            if (empty(ig_account()['token'])) throw new UserError('Connect Instagram first.');
            with_ig_lock(fn () => ig_refresh(true));
            reply(['instagram' => ig_status()]);

        case 'ig_disconnect':
            ig_disconnect();
            reply(['instagram' => ig_status()]);

        case 'hl_list':
            reply(['highlights' => array_map('admin_highlight', all_highlights()), 'limit' => server_limit()]);

        case 'hl_create':
            $title = clean_title((string) ($_POST['title'] ?? ''));
            $hl = change_highlights(function (array &$list) use ($title) {
                if (count($list) >= HL_MAX) throw new UserError('There can be up to ' . HL_MAX . ' highlights. Delete one first.');
                $hl = ['id' => new_id(), 'title' => $title, 'cover' => null, 'items' => []];
                $list[] = $hl;
                return $hl;
            });
            reply(['highlight' => admin_highlight($hl)]);

        case 'hl_rename':
            $title = clean_title((string) ($_POST['title'] ?? ''));
            $hl = change_highlights(function (array &$list) use ($id, $title) {
                $i = find_highlight($list, $id);
                $list[$i]['title'] = $title;
                return $list[$i];
            });
            reply(['highlight' => admin_highlight($hl)]);

        case 'hl_move':
            $up = ($_POST['dir'] ?? '') === 'up';
            change_highlights(function (array &$list) use ($id, $up) {
                $i = find_highlight($list, $id);
                $j = $up ? $i - 1 : $i + 1;
                if ($j >= 0 && $j < count($list)) [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            });
            reply(['highlights' => array_map('admin_highlight', all_highlights())]);

        case 'hl_delete':
            $gone = change_highlights(function (array &$list) use ($id) {
                $i = find_highlight($list, $id);
                $hl = $list[$i];
                array_splice($list, $i, 1);
                return $hl;
            });
            delete_hl_files($gone['cover']['stem'] ?? null);
            foreach ($gone['items'] as $it) delete_hl_files($it['stem']);
            reply(['ok' => true]);

        case 'hl_add':
            $item = store_hl_item((string) ($_POST['kind'] ?? ''));
            try {
                $hl = change_highlights(function (array &$list) use ($id, $item) {
                    $i = find_highlight($list, $id);
                    if (count($list[$i]['items']) >= HL_MAX_ITEMS) throw new UserError('A highlight can hold up to ' . HL_MAX_ITEMS . ' photos and videos.');
                    $list[$i]['items'][] = $item;
                    return $list[$i];
                });
            } catch (Throwable $e) {
                delete_hl_files($item['stem']);
                throw $e;
            }
            reply(['highlight' => admin_highlight($hl)]);

        case 'hl_remove':
        case 'hl_item_move':
            $item = (string) ($_POST['item'] ?? '');
            $up = ($_POST['dir'] ?? '') === 'up';
            [$hl, $gone] = change_highlights(function (array &$list) use ($id, $item, $action, $up) {
                $i = find_highlight($list, $id);
                $k = array_search($item, array_column($list[$i]['items'], 'id'), true);
                if ($k === false) throw new UserError('That photo or video is no longer there. Refresh the page.', 404);
                $gone = null;
                if ($action === 'hl_remove') {
                    $gone = $list[$i]['items'][$k];
                    array_splice($list[$i]['items'], $k, 1);
                } else {
                    $j = $up ? $k - 1 : $k + 1;
                    $items = &$list[$i]['items'];
                    if ($j >= 0 && $j < count($items)) [$items[$k], $items[$j]] = [$items[$j], $items[$k]];
                }
                return [$list[$i], $gone];
            });
            if ($gone) delete_hl_files($gone['stem']);
            reply(['highlight' => admin_highlight($hl)]);

        case 'hl_cover':
        case 'hl_cover_reset':
            $cover = null;
            if ($action === 'hl_cover') {
                ensure_social_dirs();
                $file = uploaded('file');
                if (filesize($file) > MAX_IMAGE_BYTES) throw new UserError('Photos can be up to 30 MB.', 413);
                $stem = 'h' . new_id();
                $cover = ['stem' => $stem, 'widths' => encode_widths(load_image($file), $stem, '', [320], hl_dir())[0]];
            }
            try {
                [$hl, $old] = change_highlights(function (array &$list) use ($id, $cover) {
                    $i = find_highlight($list, $id);
                    $old = $list[$i]['cover'];
                    $list[$i]['cover'] = $cover;
                    return [$list[$i], $old];
                });
            } catch (Throwable $e) {
                delete_hl_files($cover['stem'] ?? null);
                throw $e;
            }
            delete_hl_files($old['stem'] ?? null);
            reply(['highlight' => admin_highlight($hl)]);

        default:
            throw new UserError('Unknown action.', 404);
    }
} catch (UserError $e) {
    reply(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('[garnet upload] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    reply(['error' => 'Something went wrong on the server. Please try again.'], 500);
}

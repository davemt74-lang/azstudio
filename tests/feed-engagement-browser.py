#!/usr/bin/env python3
"""Real HTTP and browser acceptance for shared post conversations and moderation."""
import importlib.util
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request
import uuid

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
OUT = Path(os.environ.get('RUNNER_TEMP', '/tmp')) / 'azh_feed_engagement_browser'
OUT.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('news_fixture', ROOT / 'tests/news-feed-browser.py')
previous = importlib.util.module_from_spec(spec)
spec.loader.exec_module(previous)


def widget(page, origin, post_id):
    node = page.locator(f'[data-post-engagement][data-origin="{origin}"][data-post-id="{post_id}"]')
    expect(node.locator('[data-like]')).to_be_enabled()
    return node


def open_comments(node):
    if not node.locator('[data-discussion]').evaluate('(node)=>node.open'):
        node.locator('[data-discussion]>summary').click()
    expect(node.locator('[data-comments] > *').first).to_be_visible()
    expect(node.locator('[data-comment-compose] button[type=submit]')).to_be_enabled()
    expect(node.locator('[data-engagement-status]')).not_to_have_text('Loading comments…')


def write_comment(page, node, body):
    node.locator('[name=body]').fill(body)
    with page.expect_response(lambda response: 'feed-engagement-api.php?action=comment' in response.url and response.request.method == 'POST') as response:
        node.locator('[data-comment-send]').click()
    answer = response.value.json()
    assert response.value.status == 200, answer
    expect(node.locator('[data-engagement-status]')).to_have_text('Comment posted.')
    return answer['data']['changedComment']['id']


def api(context, base, token, action, origin, post_id, values=None, expected=200):
    body = {'origin': origin, 'postId': post_id, 'requestToken': uuid.uuid4().hex, **(values or {})}
    response = context.request.post(base + 'feed-engagement-api.php?action=' + action, data=body, headers={'X-CSRF-Token': token})
    assert response.status == expected, response.text()
    return response.json()


def state(context, base, origin, post_id, expected=200):
    response = context.request.get(base + 'feed-engagement-api.php?' + urllib.parse.urlencode({'action': 'state', 'origin': origin, 'postId': post_id}))
    assert response.status == expected, response.text()
    return response.json()


def check(browser, base, app, seeded, clip):
    guest = browser.new_context()
    state(guest, base, 'news', seeded['news'], expected=401)
    guest.close()
    contexts = {actor: previous.login(browser, base, actor) for actor in [100, 101, 102, 103]}
    pages = {actor: context.new_page() for actor, context in contexts.items()}
    errors = []
    for page in pages.values():
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.goto(base + 'feed.php')
    fan, customer, admin = pages[102], pages[103], pages[100]
    fan.goto(base + 'feed.php?search=Model+interview')
    node = widget(fan, 'production', seeded['interview'])
    node.locator('[data-like]').click()
    expect(node.locator('[data-like]')).to_have_attribute('aria-pressed', 'true')
    expect(node.locator('[data-like-count]')).to_have_text('1')
    open_comments(node)
    root_id = write_comment(fan, node, '<script>window.commentInjection=true</script> First conversation')
    assert fan.evaluate('window.commentInjection === undefined')
    original = contexts[102].new_page()
    original.goto(base + 'watch.php?id=' + seeded['interview'])
    source = widget(original, 'production', seeded['interview'])
    expect(source.locator('[data-like-count]')).to_have_text('1')
    open_comments(source)
    expect(source.locator('[data-comments]')).to_contain_text('First conversation')
    expect(source.locator('[data-comments]')).not_to_contain_text('PRIVATE_NAME')
    source.locator('[data-like]').click()
    expect(source.locator('[data-like-count]')).to_have_text('0')
    print('Feed and Watch share likes and comments, with escaped text and unlike: PASS', flush=True)

    customer.goto(base + 'feed-post.php?origin=production&id=' + seeded['interview'])
    customer_node = widget(customer, 'production', seeded['interview'])
    open_comments(customer_node)
    customer_node.locator(f'[data-comment-id="{root_id}"]').get_by_role('button', name='Reply', exact=True).click()
    reply_id = write_comment(customer, customer_node, 'A customer reply')
    fan.reload()
    node = widget(fan, 'production', seeded['interview'])
    open_comments(node)
    node.locator(f'[data-comment-id="{reply_id}"]').get_by_role('button', name='Reply', exact=True).click()
    nested_id = write_comment(fan, node, 'Thanks for the reply')
    customer.reload()
    customer.locator('#azh-aw-bell').click()
    notice = customer.locator('.azh-aw-event').filter(has_text='New reply to your comment').first
    expect(notice).to_be_visible()
    notice.get_by_role('link', name='View item').click()
    expect(customer).to_have_url(base + 'feed-post.php?origin=production&id=' + seeded['interview'] + '&comment=' + nested_id)
    expect(customer.locator(f'[data-comment-id="{nested_id}"]')).to_have_class('azh-comment azh-comment-reply is-highlighted')
    print('Replies notify the original commenter through the existing bell and open the conversation: PASS', flush=True)

    fan.reload()
    node = widget(fan, 'production', seeded['interview'])
    open_comments(node)
    own = node.locator(f'[data-comment-id="{root_id}"]')
    own.get_by_role('button', name='Edit', exact=True).click()
    node.locator('[name=body]').fill('Edited from the feed')
    node.get_by_role('button', name='Save comment', exact=True).click()
    expect(node.locator('[data-engagement-status]')).to_have_text('Comment saved.')
    expect(node.locator(f'[data-comment-id="{root_id}"]')).to_contain_text('Edited')
    fan.once('dialog', lambda dialog: dialog.accept())
    node.locator(f'[data-comment-id="{root_id}"]').get_by_role('button', name='Delete', exact=True).click()
    expect(node.locator('[data-engagement-status]')).to_have_text('Your comment was deleted.')
    expect(node.locator('[data-comments]')).not_to_contain_text('Edited from the feed')
    expect(node.locator(f'[data-comment-id="{reply_id}"]')).to_be_visible()

    def lose_comment_response(route):
        response = route.fetch()
        assert response.status == 200
        route.abort()
    fan.route('**/feed-engagement-api.php?action=comment', lose_comment_response, times=1)
    node.locator('[name=body]').fill('Retry without duplicate')
    node.locator('[data-comment-send]').click()
    expect(node.locator('[data-engagement-status]')).to_have_attribute('data-error', 'true')
    expect(node.locator('[name=body]')).to_have_value('Retry without duplicate')
    node.locator('[data-comment-send]').click()
    expect(node.locator('[data-engagement-status]')).to_have_text('Comment posted.')
    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        assert db.execute("SELECT COUNT(*) FROM feed_comments WHERE body='Retry without duplicate'").fetchone()[0] == 1
    print('Authors can edit/delete their comments, replies survive, and a lost response retries once: PASS', flush=True)

    row = node.locator(f'[data-comment-id="{reply_id}"]')
    row.get_by_role('button', name='Report', exact=True).click()
    row.locator('[name=reason]').select_option('harassment')
    row.locator('[name=detail]').fill('Please review this reply')
    row.get_by_role('button', name='Send report').click()
    expect(node.locator('[data-engagement-status]')).to_have_text('Your report has been sent to the admin team.')
    admin.goto(base + 'feed-moderation.php')
    report = admin.locator(f'[data-moderation-comment="{reply_id}"]')
    expect(report).to_contain_text('Please review this reply')
    report.get_by_role('button', name='Hide comment', exact=True).click()
    expect(admin.locator('.azh-news-success')).to_be_visible()
    fan.reload()
    node = widget(fan, 'production', seeded['interview'])
    open_comments(node)
    expect(node.locator('[data-comments]')).not_to_contain_text('A customer reply')
    customer.goto(base + 'feed-post.php?origin=production&id=' + seeded['interview'])
    customer_node = widget(customer, 'production', seeded['interview'])
    open_comments(customer_node)
    own_hidden = customer_node.locator(f'[data-comment-id="{reply_id}"]')
    expect(own_hidden).to_contain_text('Hidden by an admin')
    own_hidden.get_by_role('button', name='Edit', exact=True).click()
    customer_node.locator('[name=body]').fill('Corrected customer reply')
    customer_node.get_by_role('button', name='Save comment', exact=True).click()
    expect(own_hidden).to_contain_text('Hidden by an admin')
    admin.get_by_role('link', name='Hidden comments', exact=True).click()
    admin.locator(f'[data-moderation-comment="{reply_id}"]').get_by_role('button', name='Restore comment', exact=True).click()
    fan.reload()
    node = widget(fan, 'production', seeded['interview'])
    open_comments(node)
    expect(node.locator('[data-comments]')).to_contain_text('Corrected customer reply')
    api(contexts[102], base, previous.csrf(fan), 'moderate', 'production', seeded['interview'],
        {'commentId': reply_id, 'revision': 4, 'decision': 'hide'}, expected=403)
    print('Report, admin hide/restore, hidden-author edits, and moderation permissions: PASS', flush=True)

    for kind in ['photo', 'video', 'product']:
        admin.goto(base + 'news-admin.php')
        admin.get_by_label(kind.capitalize(), exact=True).check()
        admin.locator('[name=body]').fill('Engagement ' + kind + ' post')
        if kind == 'photo':
            admin.locator('[name=cover]').set_input_files(str(ROOT / 'assets/shop-editorial-hero-v157.webp'))
        elif kind == 'video':
            admin.locator('#post-video-upload').set_input_files(str(clip))
            expect(admin.locator('#post-upload-status')).to_have_text('Video ready to post.', timeout=30000)
        else:
            admin.locator('[name=product_id]').select_option('1' * 32)
        admin.get_by_role('button', name='Post', exact=True).click()
        expect(admin.locator('.azh-news-success')).to_be_visible()
        post_id = urllib.parse.parse_qs(urllib.parse.urlparse(admin.url).query)['edit'][0]
        fan.goto(base + 'feed.php?search=Engagement+' + kind + '+post')
        item = widget(fan, 'news', post_id)
        item.locator('[data-like]').click()
        expect(item.locator('[data-like-count]')).to_have_text('1')
        open_comments(item)
        write_comment(fan, item, 'Comment on ' + kind)
        fan.goto(base + 'feed.php?post=' + post_id)
        item = widget(fan, 'news', post_id)
        expect(item.locator('[data-like-count]')).to_have_text('1')
        expect(item.locator('[data-comment-count]')).to_have_text('1')
    for origin, post_id in [('production', seeded['ai']), ('creator', seeded['modelVideo'])]:
        fan.goto(base + f'feed-post.php?origin={origin}&id={post_id}')
        item = widget(fan, origin, post_id)
        open_comments(item)
        write_comment(fan, item, 'Discussion for ' + origin)
    print('Photo, video, product, model video and AI edit posts share the same engagement controls: PASS', flush=True)

    fan.goto(base + 'creator-club-workspace.php')
    club = widget(fan, 'club', seeded['clubs']['followers'])
    club.locator('[data-like]').click()
    open_comments(club)
    write_comment(fan, club, 'Follower-only conversation')
    fan.goto(base + 'feed.php?source=club')
    club = widget(fan, 'club', seeded['clubs']['followers'])
    expect(club.locator('[data-like-count]')).to_have_text('1')
    open_comments(club)
    expect(club.locator('[data-comments]')).to_contain_text('Follower-only conversation')
    state(contexts[103], base, 'club', seeded['clubs']['followers'], expected=404)
    club.locator('[name=body]').fill('My unsent comment')
    previous.club_action(contexts[102], base, previous.csrf(fan), {'action': 'unfollow', 'creator': '101'})
    club.locator('[data-like]').click()
    expect(club).to_contain_text('This post is unavailable.')
    expect(club.get_by_label('Your unsent comment')).to_have_value('My unsent comment')
    state(contexts[102], base, 'club', seeded['clubs']['followers'], expected=404)
    print('Creator Club discussion is shared with the feed and disappears after access revocation: PASS', flush=True)

    fan.goto(base + 'feed.php')
    fan.get_by_role('link', name='Load more', exact=True).click()
    expect(fan.locator('#feed-load-status')).not_to_have_text('Loading posts…')
    appended = fan.locator('[data-post-engagement]').nth(12)
    expect(appended.locator('[data-like]')).to_be_enabled()
    appended.locator('[data-like]').click()
    expect(appended.locator('[data-like]')).to_have_attribute('aria-pressed', 'true')
    api(contexts[102], base, 'invalid', 'like', 'news', seeded['news'], {'liked': True}, expected=403)
    assert contexts[102].request.put(base + 'feed-engagement-api.php').status == 405

    token = previous.csrf(customer)
    comment_ids = []
    for index in range(24):
        answer = api(contexts[103], base, token, 'comment', 'news', seeded['news'], {'body': f'Paged comment {index}'})
        comment_ids.append(answer['data']['changedComment']['id'])
    fan.goto(base + 'feed-post.php?origin=news&id=' + seeded['news'])
    item = widget(fan, 'news', seeded['news'])
    open_comments(item)
    expect(item.locator('[data-comment-id]')).to_have_count(20)
    item.get_by_role('button', name='Load more comments', exact=True).click()
    expect(item.locator('[data-comment-id]')).to_have_count(24)
    fan.goto(base + 'feed-post.php?origin=news&id=' + seeded['news'] + '&comment=' + comment_ids[-1])
    item = widget(fan, 'news', seeded['news'])
    expect(item.locator(f'[data-comment-id="{comment_ids[-1]}"]')).to_have_class('azh-comment is-highlighted')
    item.get_by_role('button', name='Load more comments', exact=True).click()
    expect(item.locator('[data-comment-id]')).to_have_count(24)

    own_id = write_comment(fan, item, 'Own comment before another tab edits')
    item.locator('[name=body]').fill('Unsent next comment')
    item.locator(f'[data-comment-id="{own_id}"]').get_by_role('button', name='Edit', exact=True).click()
    item.locator('[name=body]').fill('Locally retained edit')
    api(contexts[102], base, previous.csrf(fan), 'edit', 'news', seeded['news'],
        {'commentId': own_id, 'revision': 1, 'body': 'Updated in another tab'})
    item.get_by_role('button', name='Save comment', exact=True).click()
    expect(item.locator('[data-engagement-status]')).to_have_attribute('data-error', 'true')
    expect(item.locator('[name=body]')).to_have_value('Locally retained edit')
    item.get_by_role('button', name='Retry', exact=True).click()
    expect(item.locator('[data-engagement-status]')).to_have_text('')
    expect(item.locator('[name=body]')).to_have_value('Locally retained edit')
    item.get_by_role('button', name='Save comment', exact=True).click()
    expect(item.locator('[data-engagement-status]')).to_have_text('Comment saved.')
    expect(item.locator('[name=body]')).to_have_value('Unsent next comment')
    expect(item.locator(f'[data-comment-id="{own_id}"]')).to_contain_text('Locally retained edit')
    print('Load more comments and off-page notification focus avoid duplicates; stale edits recover without losing text: PASS', flush=True)

    with sqlite3.connect(app / 'storage/interviews.sqlite') as db:
        for comment_id in comment_ids:
            db.execute('INSERT INTO feed_comment_reports(id,comment_id,reporter_id,comment_revision,reason,detail,created_at) VALUES(?,?,102,1,?,?,?)',
                       (uuid.uuid4().hex, comment_id, 'spam', 'Pagination fixture report', '2020-01-01T00:00:00Z'))
    admin.goto(base + 'feed-moderation.php')
    expect(admin.locator('[data-moderation-key]')).to_have_count(20)
    before = admin.locator('[data-moderation-key]').evaluate_all('(nodes)=>nodes.map(node=>node.dataset.moderationKey)')
    api(contexts[103], base, token, 'report', 'news', seeded['news'], {'commentId': own_id, 'revision': 3, 'reason': 'other'})
    admin.route('**/feed-moderation.php?**cursor=**', lambda route: route.abort(), times=1)
    admin.get_by_role('link', name='Load more', exact=True).click()
    expect(admin.locator('[data-moderation-status]')).to_contain_text('fetch', ignore_case=True)
    expect(admin.locator('[data-moderation-key]')).to_have_count(20)
    admin.get_by_role('link', name='Load more', exact=True).click()
    expect(admin.locator('[data-moderation-status]')).to_have_text('All moderation items loaded.')
    expect(admin.locator('[data-moderation-key]')).to_have_count(24)
    keys = admin.locator('[data-moderation-key]').evaluate_all('(nodes)=>nodes.map(node=>node.dataset.moderationKey)')
    assert keys[:20] == before and len(keys) == len(set(keys))
    print('Moderation Load more retries safely and preserves older reports when a new report arrives: PASS', flush=True)
    for width in [1440, 768, 390, 320]:
        fan.set_viewport_size({'width': width, 'height': 900})
        fan.goto(base + 'feed-post.php?origin=production&id=' + seeded['interview'])
        item = widget(fan, 'production', seeded['interview'])
        open_comments(item)
        assert fan.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), width
        fan.screenshot(path=str(OUT / f'discussion-{width}.png'))
        admin.set_viewport_size({'width': width, 'height': 900})
        admin.goto(base + 'feed-moderation.php?state=history')
        assert admin.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'), width
        admin.screenshot(path=str(OUT / f'moderation-{width}.png'))
    assert errors == [], errors
    print('Load more initializes new controls, CSRF is enforced, and discussion/moderation fit all four viewport widths: PASS', flush=True)
    for context in contexts.values():
        context.close()


def run():
    with tempfile.TemporaryDirectory(prefix='azh-engagement-') as temp:
        root = Path(temp); app = root / 'www'
        previous.fixture.seed(app)
        result = subprocess.run(['php', str(ROOT / 'tests/news-feed.php'), str(app)], capture_output=True, text=True, check=True)
        seeded = json.loads(result.stdout)
        nested = app / 'studio'
        previous.fixture.seed(nested)
        nested_result = subprocess.run(['php', str(ROOT / 'tests/news-feed.php'), str(nested)], capture_output=True, text=True, check=True)
        nested_seed = json.loads(nested_result.stdout)
        clip = root / 'clip.webm'
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=pink:s=160x90:r=10',
                        '-t', '1', '-c:v', 'libvpx', '-an', str(clip)], check=True)
        sessions = root / 'sessions'; sessions.mkdir()
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0)); port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}/'
        with (OUT / 'php-server.log').open('w+') as log:
            server = subprocess.Popen(['php', '-d', f'session.save_path={sessions}', '-S',
                                       f'127.0.0.1:{port}', '-t', str(app)], stdout=log, stderr=log)
            try:
                for _ in range(100):
                    try:
                        urllib.request.urlopen(base + 'assets/favicon.svg', timeout=1).close(); break
                    except OSError:
                        time.sleep(.05)
                with sync_playwright() as pw:
                    executable = next((shutil.which(name) for name in ['chromium', 'google-chrome', 'chromium-browser'] if shutil.which(name)), None)
                    browser = pw.chromium.launch(executable_path=executable, headless=True, args=['--no-sandbox'])
                    try:
                        check(browser, base, app, seeded, clip)
                        context = previous.login(browser, base + 'studio/', 101)
                        page = context.new_page()
                        page.goto(base + 'studio/feed-post.php?origin=club&id=' + nested_seed['clubs']['followers'])
                        node = widget(page, 'club', nested_seed['clubs']['followers'])
                        node.locator('[data-like]').click()
                        expect(node.locator('[data-like-count]')).to_have_text('1')
                        open_comments(node)
                        write_comment(page, node, 'Comment under a subdirectory installation')
                        context.close()
                        print('Like and comment endpoints work under a subdirectory installation: PASS', flush=True)
                    finally:
                        browser.close()
            finally:
                server.terminate()
                try: server.wait(timeout=5)
                except subprocess.TimeoutExpired: server.kill(); server.wait()


if __name__ == '__main__':
    run()

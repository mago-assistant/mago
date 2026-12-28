// Run with: node --test .github/scripts/stale-pr-digest.test.js
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {buildDigest} = require('./stale-pr-digest.js');

const NOW = Date.parse('2026-12-28T07:00:00Z');
const daysAgo = (days) => new Date(NOW - days * 24 * 60 * 60 * 1000).toISOString();

function pr(number, overrides = {}) {
    return {
        number,
        title: `PR ${number}`,
        url: `https://github.com/o/r/pull/${number}`,
        isDraft: false,
        createdAt: daysAgo(30),
        reviewDecision: 'REVIEW_REQUIRED',
        author: {login: 'author'},
        commits: {nodes: [{commit: {committedDate: daysAgo(20)}}]},
        comments: {nodes: []},
        reviews: {nodes: []},
        reviewRequests: {nodes: []},
        ...overrides,
    };
}

const review = (login, state, days) => ({state, submittedAt: daysAgo(days), author: {login}});

test('each PR lands in the group of what it waits for, tagging who has to act', () => {
    const text = buildDigest([
        pr(1, {reviewDecision: 'CHANGES_REQUESTED', reviews: {nodes: [review('rev', 'CHANGES_REQUESTED', 10)]}}),
        pr(2, {
            reviewDecision: 'CHANGES_REQUESTED',
            commits: {nodes: [{commit: {committedDate: daysAgo(9)}}]},
            reviews: {nodes: [
                review('rev', 'CHANGES_REQUESTED', 12),
                review('other', 'APPROVED', 12),
                review('rev', 'COMMENTED', 11),
            ]},
        }),
        pr(3, {reviewRequests: {nodes: [{requestedReviewer: {login: 'rev'}}]}}),
        pr(4),
        pr(5, {reviewDecision: 'APPROVED', reviews: {nodes: [review('rev', 'APPROVED', 8)]}}),
    ], NOW, {author: 'UAUTHOR', rev: 'UREV'});

    assert.equal(text, [
        'PRs idle for 7 days or more',
        '',
        '*Waiting for changes*',
        '• <https://github.com/o/r/pull/1|#1> PR 1: idle 10 days, waiting for changes (<@UAUTHOR>)',
        '',
        '*Waiting for a re-review*',
        '• <https://github.com/o/r/pull/2|#2> PR 2: idle 9 days, waiting for a re-review (<@UREV>)',
        '',
        '*Waiting for a review*',
        '• <https://github.com/o/r/pull/3|#3> PR 3: idle 2 weeks, waiting for a review (<@UREV>)',
        '• <https://github.com/o/r/pull/4|#4> PR 4: idle 2 weeks, waiting for a review (<!channel>)',
        '',
        '*Waiting for a merge*',
        '• <https://github.com/o/r/pull/5|#5> PR 5: idle 8 days, waiting for a merge (<@UAUTHOR>)',
    ].join('\n'));
});

test('a commit pushed after the change request counts from its push, not from when it was committed', () => {
    const pushedAfterRequest = pr(1, {
        reviewDecision: 'CHANGES_REQUESTED',
        commits: {nodes: [{commit: {committedDate: daysAgo(14), checkSuites: {nodes: [{createdAt: daysAgo(9)}]}}}]},
        reviews: {nodes: [review('rev', 'CHANGES_REQUESTED', 11)]},
    });

    assert.match(buildDigest([pushedAfterRequest], NOW, {}), /idle 9 days, waiting for a re-review \(rev\)$/);
});

test('without a decision from GitHub, the latest reviews decide', () => {
    const noDecision = {reviewDecision: null};

    assert.match(
        buildDigest([pr(1, {...noDecision, reviews: {nodes: [review('rev', 'APPROVED', 8)]}})], NOW, {}),
        /waiting for a merge \(author\)$/
    );
    assert.match(
        buildDigest([pr(2, {...noDecision, reviews: {nodes: [review('rev', 'CHANGES_REQUESTED', 8)]}})], NOW, {}),
        /waiting for changes \(author\)$/
    );
    assert.match(buildDigest([pr(3, noDecision)], NOW, {}), /waiting for a review \(<!channel>\)$/);
});

test('a PR a bot opened tags the bot PR owner instead of the bot', () => {
    const botPr = pr(1, {reviewDecision: 'APPROVED', author: {login: 'github-actions', __typename: 'Bot'}});

    assert.match(buildDigest([botPr], NOW, {}), /waiting for a merge \(michielgerritsen\)$/);
});

test('recent activity, drafts and nothing idle post nothing', () => {
    assert.equal(buildDigest([
        pr(1, {comments: {nodes: [{createdAt: daysAgo(6)}]}}),
        pr(2, {isDraft: true}),
        pr(3, {reviews: {nodes: [review('rev', 'COMMENTED', 2)]}}),
    ], NOW, {}), null);
});

test('someone outside the channel is named without a tag, and a title cannot inject markup', () => {
    const text = buildDigest([pr(7, {title: 'Fix <!here> & co'})], NOW, {});

    assert.match(text, /Fix &lt;!here&gt; &amp; co: idle 2 weeks/);
    assert.match(buildDigest([pr(8, {reviewDecision: 'APPROVED'})], NOW, {}), /waiting for a merge \(author\)$/);
});

// Posts one Slack message with the open PRs nobody has touched for a while, grouped by what they
// wait for, so each person is pinged once. Run by .github/workflows/stale-pr-digest.yml.

// A PR is idle after this many days without a commit, review or comment.
const IDLE_DAYS = 7;

// Tagged instead of the author when a bot opened the PR, such as the PR into main the QA release flow opens.
const BOT_PR_OWNER = 'michielgerritsen';

const DAY = 24 * 60 * 60 * 1000;

const GROUPS = {
    changes: 'waiting for changes',
    reReview: 'waiting for a re-review',
    firstReview: 'waiting for a review',
    merge: 'waiting for a merge',
};

const QUERY = `
query($owner: String!, $repo: String!, $cursor: String) {
  repository(owner: $owner, name: $repo) {
    pullRequests(states: OPEN, first: 50, after: $cursor) {
      pageInfo { hasNextPage endCursor }
      nodes {
        number
        title
        url
        isDraft
        createdAt
        reviewDecision
        author { login __typename }
        commits(last: 1) { nodes { commit { committedDate checkSuites(first: 1) { nodes { createdAt } } } } }
        comments(last: 1) { nodes { createdAt } }
        reviews(last: 100) { nodes { state submittedAt author { login } } }
        reviewRequests(first: 20) {
          nodes { requestedReviewer { ... on User { login } ... on Team { slug } } }
        }
      }
    }
  }
}`;

const time = (value) => (value ? Date.parse(value) : 0);

// The commit date is when it was committed locally, which can be days before the push; the head commit's first
// check suite is created when it is pushed
function lastPush(pr) {
    const commit = pr.commits.nodes[0]?.commit;

    return Math.max(time(commit?.committedDate), time(commit?.checkSuites?.nodes[0]?.createdAt));
}

// The person who has to act on the PR as its author
const authorOf = (pr) => (pr.author?.__typename === 'Bot' ? BOT_PR_OWNER : pr.author?.login);

/**
 * What the PR waits for and who has to act, or null while it is a draft
 */
function classify(pr) {
    if (pr.isDraft) {
        return null;
    }

    // A reviewer's latest approve or request decides; a later comment does not withdraw it
    const decisions = new Map();
    for (const review of pr.reviews.nodes) {
        if (review.submittedAt && ['APPROVED', 'CHANGES_REQUESTED', 'DISMISSED'].includes(review.state)) {
            decisions.set(review.author?.login, review);
        }
    }
    const requested = [...decisions.values()].filter((review) => review.state === 'CHANGES_REQUESTED');
    const approved = [...decisions.values()].some((review) => review.state === 'APPROVED');
    // GitHub only gives a decision on a branch that requires a review; elsewhere derive it the same way
    const decision = pr.reviewDecision
        ?? (requested.length ? 'CHANGES_REQUESTED' : (approved ? 'APPROVED' : 'REVIEW_REQUIRED'));

    if (decision === 'APPROVED') {
        return {group: 'merge', people: [authorOf(pr)]};
    }

    if (decision === 'CHANGES_REQUESTED') {
        const lastRequest = Math.max(0, ...requested.map((review) => time(review.submittedAt)));

        return lastPush(pr) > lastRequest
            ? {group: 'reReview', people: requested.map((review) => review.author?.login)}
            : {group: 'changes', people: [authorOf(pr)]};
    }

    const reviewers = pr.reviewRequests.nodes
        .map((request) => request.requestedReviewer?.login ?? request.requestedReviewer?.slug)
        .filter(Boolean);

    return {group: 'firstReview', people: reviewers};
}

function lastActivity(pr) {
    return Math.max(
        time(pr.createdAt),
        lastPush(pr),
        time(pr.comments.nodes[0]?.createdAt),
        ...pr.reviews.nodes.map((review) => time(review.submittedAt))
    );
}

function idleFor(days) {
    return days < 14 ? `${days} days` : `${Math.floor(days / 7)} weeks`;
}

// Slack reads &, < and > as markup in a message
const escape = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/**
 * The digest text, or null when no PR is idle
 *
 * @param {object[]} prs Open PRs as the GraphQL query returns them
 * @param {number} now Milliseconds since the epoch
 * @param {Object<string, string>} slackIds GitHub login to Slack user ID, for the people in the channel
 */
function buildDigest(prs, now, slackIds) {
    const mention = (login) => (slackIds[login] ? `<@${slackIds[login]}>` : escape(login));
    const lines = Object.fromEntries(Object.keys(GROUPS).map((group) => [group, []]));

    for (const pr of [...prs].sort((a, b) => a.number - b.number)) {
        const days = Math.floor((now - lastActivity(pr)) / DAY);
        const need = classify(pr);
        if (need === null || days < IDLE_DAYS) {
            continue;
        }
        const people = [...new Set(need.people.filter(Boolean))];
        // Nobody requested for a first review: the whole channel is asked
        const who = people.length ? people.map(mention).join(', ') : '<!channel>';
        lines[need.group].push(
            `• <${pr.url}|#${pr.number}> ${escape(pr.title)}: idle ${idleFor(days)}, ${GROUPS[need.group]} (${who})`
        );
    }

    const sections = Object.entries(lines)
        .filter(([, groupLines]) => groupLines.length)
        .map(([group, groupLines]) => {
            const heading = GROUPS[group][0].toUpperCase() + GROUPS[group].slice(1);
            return `*${heading}*\n${groupLines.join('\n')}`;
        });

    return sections.length ? `PRs idle for ${IDLE_DAYS} days or more\n\n${sections.join('\n\n')}` : null;
}

async function openPullRequests(github, owner, repo) {
    const prs = [];
    let cursor = null;
    do {
        const page = (await github.graphql(QUERY, {owner, repo, cursor})).repository.pullRequests;
        prs.push(...page.nodes);
        cursor = page.pageInfo.hasNextPage ? page.pageInfo.endCursor : null;
    } while (cursor);

    return prs;
}

module.exports = async ({github, context, core}) => {
    const slackIds = JSON.parse(process.env.SLACK_USER_IDS || '{}');
    const prs = await openPullRequests(github, context.repo.owner, context.repo.repo);
    const text = buildDigest(prs, Date.now(), slackIds);

    if (text === null) {
        core.info('No PR is idle; nothing posted.');
        return;
    }
    if (process.env.DRY_RUN === 'true' || !process.env.SLACK_WEBHOOK_URL) {
        core.info(`Not posted (dry run or no webhook):\n${text}`);
        return;
    }

    const response = await fetch(process.env.SLACK_WEBHOOK_URL, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({text}),
    });
    if (!response.ok) {
        core.setFailed(`Slack answered ${response.status}: ${await response.text()}`);
    }
};

module.exports.buildDigest = buildDigest;
module.exports.IDLE_DAYS = IDLE_DAYS;

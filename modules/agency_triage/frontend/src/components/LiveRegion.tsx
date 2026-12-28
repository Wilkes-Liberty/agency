import { useEffect, useRef, useState } from 'react';
import type { QueueIssue } from '../types';

const THROTTLE_MS = 10_000;

export function LiveRegion({ issues }: { issues: QueueIssue[] }): JSX.Element {
  const previous = useRef<QueueIssue[] | null>(null);
  const lastSpoken = useRef(0);
  const [message, setMessage] = useState('');

  useEffect(() => {
    const prior = previous.current;
    previous.current = issues;
    if (prior === null) {
      return;
    }
    const priorKeys = new Set(prior.map((issue) => issue.key));
    const newCount = issues.filter((issue) => !priorKeys.has(issue.key)).length;
    const priorBreached = new Set(
      prior.filter((issue) => issue.sla?.breached).map((issue) => issue.key),
    );
    const newBreaches = issues.filter(
      (issue) => issue.sla?.breached && !priorBreached.has(issue.key),
    ).length;
    if (newCount === 0 && newBreaches === 0) {
      return;
    }
    const now = Date.now();
    if (now - lastSpoken.current < THROTTLE_MS) {
      return;
    }
    lastSpoken.current = now;
    const parts: string[] = [];
    if (newCount > 0) {
      parts.push(
        newCount === 1
          ? 'One new ticket in the queue.'
          : `${newCount} new tickets in the queue.`,
      );
    }
    if (newBreaches > 0) {
      parts.push(
        newBreaches === 1
          ? 'One ticket is now past its SLA.'
          : `${newBreaches} tickets are now past their SLA.`,
      );
    }
    setMessage(parts.join(' '));
  }, [issues]);

  return (
    <div className="agency-triage__live" aria-live="polite" aria-atomic="true">
      {message}
    </div>
  );
}

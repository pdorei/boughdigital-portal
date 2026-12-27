import React from 'react';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';

/** Loading, error and loaded states of useResource. Children receive the data. */
export default function Resource({ resource, label = 'Loading', children }) {
    if (resource.data === null) {
        return resource.error ? <ErrorState title="Could not load this" copy={resource.error} /> : resource.loading ? <LoadingState label={label} /> : null;
    }

    return (
        <>
            {resource.error ? <ErrorState title="Could not refresh this" copy={resource.error} /> : null}
            {children(resource.data)}
        </>
    );
}

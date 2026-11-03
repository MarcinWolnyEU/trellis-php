# The keys of a CI file, by position (round 24, corrected in round 25)

Every key of the six CI formats the safeguard inspection reads, taken from the documentation of each CI on 2026-11-14 (the page is linked in every row), with what the documentation says the key can do and how the inspection reads it. This is the table rule C1 of round 24 asks for; [`safeguards.md`](safeguards.md), "Round 24", says how it is used. Round 24 generated the table from research files that are not part of the repository; round 25 corrected rows by hand after the review of round 24 (the GitLab `spec` rows, the GitHub `on.<event>` filters and `format`/`join`/`toJSON`/`fromJSON`, Travis `concat()`, the Semaphore promotions, three Jenkins `matrix` rows, and the rows now marked `neutral (open)`).

- **can**: `run` the key can keep a pipeline, a job or a step from running; `gate` it can let a failure pass; `var` it sets a variable or a parameter that a condition or a script reads; `code` it holds or selects the commands that run; `neutral` none of these.
- **reading**: `evaluated` the walker reads the key as the CI does, in the forms the cell names (a reading of the code written for the row; not every such row is pinned by a test: the review of round 24 found 88 of the 307 `evaluated` rows with a one-word key in no test of the round-24 CI suite (now in `CiRepositoriesTest`, `GitlabWalkerTest`, `CiKeysTest` and `CiBudgetTest`), its fixture (now `tests/Safeguards/Fixtures/ci-repositories/gating-keys.txt`) or the round-24 conditions suite (now in `CiConditionsTest` and `CiPatternsTest`)); `costs credit` what depends on the key reads `configured`; `neutral` the key changes neither; `neutral (open)` the key can keep the job from running or let its failure pass (`can` is `run` or `gate`), but the inspection does not evaluate it and trusts it not to, so a file that uses it that way can still read `structurally-wired` (an open item; the groups are in `LOOSE_ENDS.md`). A key that stands in a position with a list (`CiKeys`) and is not on it costs the credit of what stands there, whatever this table says of other keys. The root and job positions of each CI but Travis have lists, and so do the steps of GitHub and CircleCI; since round 25 a file is also checked against the schema of its CI where the CI's docs or source give one (GitLab's entries, GitHub's workflow schema, Semaphore's v1.0 schema, CircleCI's root, job, Docker image and `run` keys, Jenkins' declarative sections, `when` and `post` conditions, `options` and `tools`), and a key the CI refuses makes the whole file uncredited (`CiRefusal`). Positions that still have no list are open items: Travis keys (Travis repairs a key it does not know instead of refusing the file; only the types of the keys the walker reads are checked), CircleCI workflow-entry keys beyond the job's parameters, GitHub `with:` inputs, the contents of GitLab `secrets:`, `id_tokens:` and `dast_configuration`, and the contents of Jenkins `environment`, `parameters` and `triggers`.

| CI | rows | evaluated | costs credit | neutral | of them `neutral (open)` |
|---|---:|---:|---:|---:|---:|
| GitHub Actions | 122 | 61 | 11 | 50 | 12 |
| GitLab CI | 204 | 60 | 30 | 114 | 11 |
| Travis CI | 105 | 61 | 4 | 40 | 9 |
| CircleCI | 148 | 49 | 14 | 85 | 6 |
| Jenkins (declarative pipeline) | 140 | 50 | 17 | 73 | 14 |
| Semaphore | 89 | 30 | 5 | 54 | 10 |

## GitHub Actions

| position | key | can | reading | documentation |
|---|---|---|---|---|
| root | `name` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#name) |
| root | `run-name` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#run-name) |
| root | `on` | run | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#on) |
| root | `permissions` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#permissions) |
| root | `env` | var | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#env) |
| root | `defaults` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#defaults) |
| root | `concurrency` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency) |
| root | `cache-mode` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#cache-mode) |
| root | `jobs` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobs) |
| on | `<event_name>` | run | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows) |
| on.event | `types` | run | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onevent_nametypes) |
| on.event | `branches` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass (`branches: [main]` with `paths-ignore: ['**']` reads wired); only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushbranchestagsbranches-ignoretags-ignore) |
| on.event | `branches-ignore` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass (`branches-ignore: ['*', '*/**']` reads wired); only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushbranchestagsbranches-ignoretags-ignore) |
| on.event | `tags` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass; only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushbranchestagsbranches-ignoretags-ignore) |
| on.event | `tags-ignore` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass; only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushbranchestagsbranches-ignoretags-ignore) |
| on.event | `paths` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass; only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushpull_requestpull_request_targetpathspaths-ignore) |
| on.event | `paths-ignore` | run | neutral (open): can keep the workflow from running; not evaluated, trusted: a filter is read as letting some ref or path pass (`branches: [main]` with `paths-ignore: ['**']` reads wired); only a literal `branches-ignore: '**'` on every trigger with no tag filter is evaluated, and never runs the workflow (`GithubWorlds::silenced()`) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onpushpull_requestpull_request_targetpathspaths-ignore) |
| on.schedule | `cron` | run | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onschedule) |
| on.schedule | `timezone` | neutral | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onschedule) |
| on.workflow_run | `workflows` | run | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_runworkflows) |
| on.workflow_call | `inputs` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callinputs) |
| on.workflow_call | `outputs` | var | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_calloutputs) |
| on.workflow_call | `secrets` | var | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callsecrets) |
| on.workflow_call.inputs | `type` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callinputsinput_idtype) |
| on.workflow_call.inputs | `default` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callinputs) |
| on.workflow_call.inputs | `required` | run | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callinputs) |
| on.workflow_call.inputs | `description` | neutral | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callinputs) |
| on.workflow_call.outputs | `value` | var | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_calloutputs) |
| on.workflow_call.outputs | `description` | neutral | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_calloutputs) |
| on.workflow_call.secrets | `required` | run | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callsecretssecret_idrequired) |
| on.workflow_call.secrets | `description` | neutral | evaluated: the events of the workflow are the worlds of an `if:` (`GithubWorlds`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_callsecrets) |
| on.workflow_dispatch | `inputs` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs) |
| on.workflow_dispatch.inputs | `type` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputsinput_idtype) |
| on.workflow_dispatch.inputs | `required` | neutral | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputsinput_idrequired) |
| on.workflow_dispatch.inputs | `default` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs) |
| on.workflow_dispatch.inputs | `options` | var | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs) |
| on.workflow_dispatch.inputs | `description` | neutral | evaluated: `inputs.*` are empty in a run of any event but `workflow_dispatch` and a call (whose event is the caller's: `GreenAtoms::input()`); a workflow that only runs by hand or when called does not gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatchinputs) |
| defaults | `run` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#defaultsrun) |
| defaults.run | `shell` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#defaultsrunshell) |
| defaults.run | `working-directory` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#defaultsrunworking-directory) |
| concurrency | `group` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency) |
| concurrency | `cancel-in-progress` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency) |
| concurrency | `queue` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#concurrency) |
| job | `name` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idname) |
| job | `permissions` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idpermissions) |
| job | `needs` | run | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idneeds) |
| job | `if` | run | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idif) |
| job | `runs-on` | neutral | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idruns-on) |
| job | `snapshot` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idsnapshot) |
| job | `environment` | run | neutral (open): can keep the job from running (a protection rule of the environment, such as required reviewers, holds the job); not evaluated, trusted; on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idenvironment) |
| job | `concurrency` | run | neutral (open): can keep the job from running; not evaluated, trusted; on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idconcurrency) |
| job | `cache-mode` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcache-mode) |
| job | `outputs` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idoutputs) |
| job | `env` | var | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idenv) |
| job | `defaults` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_iddefaults) |
| job.defaults | `run` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_iddefaultsrun) |
| job.defaults.run | `shell` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_iddefaultsrunshell) |
| job.defaults.run | `working-directory` | code | evaluated: `shell` and `working-directory` | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_iddefaultsrunworking-directory) |
| job | `steps` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idsteps) |
| job | `timeout-minutes` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idtimeout-minutes) |
| job | `strategy` | var | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategy) |
| job.strategy | `matrix` | var | evaluated: every cell is a world | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategymatrix) |
| job.strategy.matrix | `include` | var | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategymatrixinclude) |
| job.strategy.matrix | `exclude` | run | evaluated: applied to the cells; a matrix that excludes every combination does not run the job | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategymatrixexclude) |
| job.strategy | `fail-fast` | run | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategyfail-fast) |
| job.strategy | `max-parallel` | neutral | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstrategymax-parallel) |
| job | `continue-on-error` | gate | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontinue-on-error) |
| job | `container` | neutral | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainer) |
| job.container | `image` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainerimage) |
| job.container | `credentials` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainercredentials) |
| job.container | `env` | var | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainerenv) |
| job.container | `ports` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainerports) |
| job.container | `volumes` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontainervolumes) |
| job.container | `options` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idcontaineroptions) |
| job | `services` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservices) |
| job.services | `image` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idimage) |
| job.services | `credentials` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idcredentials) |
| job.services | `env` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idenv) |
| job.services | `ports` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idports) |
| job.services | `volumes` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idvolumes) |
| job.services | `options` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idoptions) |
| job.services | `command` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_idcommand) |
| job.services | `entrypoint` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idservicesservice_identrypoint) |
| job | `uses` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_iduses) |
| job | `with` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idwith) |
| job | `secrets` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idsecrets) |
| job.secrets | `inherit` | var | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idsecretsinherit) |
| job(reusable-call) | `(allowed keys)` | neutral | neutral: a called workflow is recorded as an external | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/reusing-workflow-configurations#supported-keywords-for-jobs-that-call-a-reusable-workflow) |
| job.environment | `name` | var | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idenvironment) |
| job.environment | `url` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idenvironment) |
| job.environment | `deployment` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idenvironment) |
| step | `id` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsid) |
| step | `if` | run | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsif) |
| step | `name` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsname) |
| step | `uses` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsuses) |
| step | `run` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsrun) |
| step | `working-directory` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsworking-directory) |
| step | `shell` | code | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsshell) |
| step | `with` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepswith) |
| step.with | `args` | code | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepswithargs) |
| step.with | `entrypoint` | code | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepswithentrypoint) |
| step | `env` | var | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsenv) |
| step | `continue-on-error` | gate | evaluated | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepscontinue-on-error) |
| step | `timeout-minutes` | neutral | neutral | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepstimeout-minutes) |
| step | `background` | gate | costs credit: not on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsbackground) |
| step | `wait` | gate | costs credit: not on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepswait) |
| step | `wait-all` | gate | costs credit: not on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepswait-all) |
| step | `cancel` | gate | costs credit: not on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepscancel) |
| step | `parallel` | code | costs credit: not on the list of its position | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#jobsjob_idstepsparallel) |
| expression | `success()` | run | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#success) |
| expression | `always()` | run | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#always) |
| expression | `cancelled()` | run | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#cancelled) |
| expression | `failure()` | run | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#failure) |
| expression | `contains(search, item)` | var | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#contains) |
| expression | `startsWith(s, v)` | var | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#startswith) |
| expression | `endsWith(s, v)` | var | evaluated: in the forms `GreenAtoms` and `GreenValues` list; **costs credit**: any other form (an `env:` value of another form shows nothing) | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#endswith) |
| expression | `format(str, v0, ...)` | var | costs credit: no form of it is read (`GreenAtoms`, `GreenValues`): an `if:` with it is not one the policy decides, and an `env:` value with it shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#format) |
| expression | `join(array, sep)` | var | costs credit: no form of it is read (`GreenAtoms`, `GreenValues`): an `if:` with it is not one the policy decides, and an `env:` value with it shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#join) |
| expression | `toJSON(value)` | var | costs credit: no form of it is read (`GreenAtoms`, `GreenValues`): an `if:` with it is not one the policy decides, and an `env:` value with it shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#tojson) |
| expression | `fromJSON(value)` | var | costs credit: no form of it is read (`GreenAtoms`, `GreenValues`): an `if:` with it is not one the policy decides, and an `env:` value with it shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#fromjson) |
| expression | `hashFiles(path, ...)` | var | costs credit: an expression outside the listed forms shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#context-availability) |
| expression | `case(pred1, val1, ..., default)` | var | costs credit: an expression outside the listed forms shows nothing | [docs](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#case) |

## GitLab CI

| position | key | can | reading | documentation |
|---|---|---|---|---|
| root | `default` | code | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#default) |
| root | `include` | code | evaluated: a local path is read and merged (`GitlabIncludes`); GitLab's scanner templates add jobs and variables of their own; **costs credit**: any other entry (remote, project, component, another template, `rules:`, a missing file) | [docs](https://docs.gitlab.com/ci/yaml/#include) |
| root | `stages` | run | evaluated: GitLab refuses a job whose stage (`test` when it names none) is not one of the stages (nested lists from anchors flattened, `.pre` and `.post` added): no pipeline, the job does not gate (`GitlabJobs::refused()`); a file whose every job is in `.pre` or `.post` does not run | [docs](https://docs.gitlab.com/ci/yaml/#stages) |
| root | `variables` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#default-variables) |
| root | `workflow` | run | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#workflow) |
| root | `spec` | var | neutral: in the main file the `spec:` header document is skipped and the configuration after it is read; **costs credit**: `$[[` in the main file, and a `spec:` header in an included file (rows `spec` below) | [docs](https://docs.gitlab.com/ci/yaml/#spec) |
| root | `image` | neutral | evaluated | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#globally-defined-image-services-cache-before_script-after_script) |
| root | `services` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#globally-defined-image-services-cache-before_script-after_script) |
| root | `cache` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#globally-defined-image-services-cache-before_script-after_script) |
| root | `before_script` | code | evaluated | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#globally-defined-image-services-cache-before_script-after_script) |
| root | `after_script` | gate | evaluated | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#globally-defined-image-services-cache-before_script-after_script) |
| root | `<job name>` | code | neutral | [docs](https://docs.gitlab.com/ci/yaml/#extends) |
| default | `after_script` | gate | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#after_script) |
| default | `artifacts` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#artifacts) |
| default | `before_script` | code | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#before_script) |
| default | `cache` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#cache) |
| default | `hooks` | code | neutral | [docs](https://docs.gitlab.com/ci/yaml/#hooks) |
| default | `id_tokens` | var | neutral | [docs](https://docs.gitlab.com/ci/yaml/#id_tokens) |
| default | `image` | neutral | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#image) |
| default | `interruptible` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.gitlab.com/ci/yaml/#interruptible) |
| default | `retry` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#retry) |
| default | `services` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#services) |
| default | `tags` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#tags) |
| default | `timeout` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#default) |
| include | `local` | code | evaluated: read and merged | [docs](https://docs.gitlab.com/ci/yaml/#includelocal) |
| include | `project` | code | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeproject) |
| include | `file` | code | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeproject) |
| include | `ref` | code | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeproject) |
| include | `remote` | code | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeremote) |
| include | `template` | code | evaluated: the scanner templates (`GitlabJobs::onlyTemplates()`); **costs credit**: any other template | [docs](https://docs.gitlab.com/ci/yaml/#includetemplate) |
| include | `component` | code | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includecomponent) |
| include | `inputs` | var | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeinputs) |
| include | `rules` | run | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includerules) |
| include | `integrity` | run | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includeintegrity) |
| include | `cache` | neutral | costs credit: the entry is not read, and the file is not credited | [docs](https://docs.gitlab.com/ci/yaml/#includecache) |
| workflow | `name` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#workflowname) |
| workflow | `rules` | run | evaluated: with the rules of each job, in one world (`GitlabRules::added()`) | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow | `auto_cancel` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.gitlab.com/ci/yaml/#workflowauto_cancelon_job_failure) |
| workflow.rule | `if` | run | evaluated: over the worlds, with the rules of each job; a variable it reads is no guard in the scripts | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `changes` | run | evaluated: `if` over the worlds, `when` `always` only, `changes`/`exists` either way | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `exists` | run | evaluated: `if` over the worlds, `when` `always` only, `changes`/`exists` either way | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `when` | run | evaluated: `if` over the worlds, `when` `always` only, `changes`/`exists` either way | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `variables` | var | evaluated: a variable a rule sets has a value that is not known in the conditions and scripts of a job | [docs](https://docs.gitlab.com/ci/yaml/#workflowrulesvariables) |
| workflow.rule | `auto_cancel` | run | neutral (open): can keep the job from running; not evaluated, trusted; tolerated by GitLab without effect (`auto_cancel`, `start_in`, `allow_failure`, `needs`); **costs credit**: any other key | [docs](https://docs.gitlab.com/ci/yaml/#workflowrulesauto_cancel) |
| workflow.rule | `start_in` | neutral | neutral: tolerated by GitLab without effect (`auto_cancel`, `start_in`, `allow_failure`, `needs`); **costs credit**: any other key | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `allow_failure` | neutral | neutral: tolerated by GitLab without effect (`auto_cancel`, `start_in`, `allow_failure`, `needs`); **costs credit**: any other key | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| workflow.rule | `needs` | neutral | neutral: tolerated by GitLab without effect (`auto_cancel`, `start_in`, `allow_failure`, `needs`); **costs credit**: any other key | [docs](https://docs.gitlab.com/ci/yaml/#workflowrules) |
| spec | `inputs` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputs) |
| spec | `include` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinclude) |
| spec | `component` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#speccomponent) |
| spec | `description` | neutral | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specdescription) |
| spec.inputs | `default` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputsdefault) |
| spec.inputs | `description` | neutral | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputsdescription) |
| spec.inputs | `options` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputsoptions) |
| spec.inputs | `regex` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputsregex) |
| spec.inputs | `rules` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputsrules) |
| spec.inputs | `type` | var | costs credit: a main file whose text holds `$[[` is not read as a whole (`CiRefusal::of()`: "the file interpolates $[[ … ]], which is not read"), and an included file with a `spec:` header document or with `$[[` is not read (the reader of `CiConfigs::parseYaml()`), so its entry stays in `include:` and costs the credit; a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#specinputstype) |
| variables | `value` | var | evaluated: the value as it is written; **costs credit**: a condition that reads a value with a `$` in it, or one that is no scalar | [docs](https://docs.gitlab.com/ci/yaml/#variablesvalue) |
| variables | `description` | neutral | evaluated: the value as it is written; **costs credit**: a condition that reads a value with a `$` in it, or one that is no scalar | [docs](https://docs.gitlab.com/ci/yaml/#variablesdescription) |
| variables | `options` | var | evaluated: the value as it is written; **costs credit**: a condition that reads a value with a `$` in it, or one that is no scalar | [docs](https://docs.gitlab.com/ci/yaml/#variablesoptions) |
| variables | `expand` | var | evaluated: the value as it is written; **costs credit**: a condition that reads a value with a `$` in it, or one that is no scalar | [docs](https://docs.gitlab.com/ci/yaml/#variablesexpand) |
| job | `script` | code | evaluated: one shell script, with the `before_script` of `default:` in front when the job sets none; a `!reference` in it that names nothing makes the job non-gating | [docs](https://docs.gitlab.com/ci/yaml/#script) |
| job | `before_script` | code | evaluated: one shell script, with the `before_script` of `default:` in front when the job sets none; a `!reference` in it that names nothing makes the job non-gating | [docs](https://docs.gitlab.com/ci/yaml/#before_script) |
| job | `after_script` | gate | evaluated: does not gate (a failure there does not fail the job) | [docs](https://docs.gitlab.com/ci/yaml/#after_script) |
| job | `run` | code | evaluated: the `script` of each step is read with the job's script; **costs credit**: a YAML tag anywhere in `run:` | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job | `hooks` | code | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#hooks) |
| job | `extends` | code | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#extends) |
| job | `trigger` | code | costs credit: a trigger job runs no script ("Jobs with trigger can only use a limited set of GitLab CI/CD configuration keywords"): a job with `trigger:` does not gate; recorded as an external | [docs](https://docs.gitlab.com/ci/yaml/#trigger) |
| job | `release` | code | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#release) |
| job | `allow_failure` | gate | costs credit: in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#allow_failure) |
| job | `when` | run | evaluated: `on_success`, `always`, `delayed` (with a `start_in`: GitLab refuses it without one) start by themselves; **costs credit**: any other value | [docs](https://docs.gitlab.com/ci/yaml/#when) |
| job | `start_in` | run | evaluated: `when: delayed` without it is refused | [docs](https://docs.gitlab.com/ci/yaml/#start_in) |
| job | `manual_confirmation` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#manual_confirmation) |
| job | `rules` | run | evaluated: over the worlds of `CiConditions` | [docs](https://docs.gitlab.com/ci/yaml/#rules) |
| job | `only` | run | evaluated: over the worlds of `CiConditions` | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#only--except) |
| job | `except` | run | evaluated: over the worlds of `CiConditions` | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#only--except) |
| job | `needs` | run | evaluated: a job that needs or depends on one that does not run by itself waits; GitLab refuses a need or a dependency of a job the file does not have (`GitlabJobs::refused()`) | [docs](https://docs.gitlab.com/ci/yaml/#needs) |
| job | `dependencies` | run | evaluated: a job that needs or depends on one that does not run by itself waits; GitLab refuses a need or a dependency of a job the file does not have (`GitlabJobs::refused()`) | [docs](https://docs.gitlab.com/ci/yaml/#dependencies) |
| job | `stage` | run | evaluated: a stage that is not one of the stages makes GitLab refuse the file; a file whose every job is in `.pre` or `.post` does not run | [docs](https://docs.gitlab.com/ci/yaml/#stage) |
| job | `variables` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#job-variables) |
| job | `inherit` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#inherit) |
| job | `parallel` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#parallel) |
| job | `inputs` | var | costs credit: not on the list of its position | [docs](https://docs.gitlab.com/ci/yaml/#inputs) |
| job | `secrets` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#secrets) |
| job | `id_tokens` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#id_tokens) |
| job | `identity` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#identity) |
| job | `environment` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.gitlab.com/ci/yaml/#environment) |
| job | `interruptible` | run | neutral (open): can keep the job from running; not evaluated, trusted; on the list of its position | [docs](https://docs.gitlab.com/ci/yaml/#interruptible) |
| job | `resource_group` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#resource_group) |
| job | `retry` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#retry) |
| job | `timeout` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#timeout) |
| job | `tags` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#tags) |
| job | `image` | neutral | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#image) |
| job | `services` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#services) |
| job | `cache` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#cache) |
| job | `artifacts` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#artifacts) |
| job | `coverage` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#coverage) |
| job | `dast_configuration` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#dast_configuration) |
| job | `description` | neutral | costs credit: not on the list of its position | [docs](https://docs.gitlab.com/ci/yaml/#description) |
| job | `pages` | neutral | neutral | [docs](https://docs.gitlab.com/ci/yaml/#pages) |
| rule | `if` | run | evaluated: over the worlds, first match, with the `workflow:` rules; a variable it reads is no guard in the script of the job | [docs](https://docs.gitlab.com/ci/yaml/#rulesif) |
| rule | `changes` | run | evaluated: `allow_failure` in a rule costs the credit of the job in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#ruleschanges) |
| rule | `exists` | run | evaluated: `allow_failure` in a rule costs the credit of the job in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#rulesexists) |
| rule | `when` | run | evaluated: `allow_failure` in a rule costs the credit of the job in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#ruleswhen) |
| rule | `allow_failure` | gate | evaluated: `allow_failure` in a rule costs the credit of the job in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#rulesallow_failure) |
| rule | `needs` | run | costs credit: a rule with `needs:` is not shown to add the job; a key that is not a key of a rule makes GitLab refuse the file | [docs](https://docs.gitlab.com/ci/yaml/#rulesneeds) |
| rule | `variables` | var | evaluated: `allow_failure` in a rule costs the credit of the job in every form but `false` | [docs](https://docs.gitlab.com/ci/yaml/#rulesvariables) |
| rule | `interruptible` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.gitlab.com/ci/yaml/#rulesinterruptible) |
| rule | `start_in` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.gitlab.com/ci/yaml/#start_in) |
| rule.changes | `paths` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#ruleschangespaths) |
| rule.changes | `compare_to` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#ruleschangescompare_to) |
| rule.changes | `regexp` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#ruleschangesregexp) |
| rule.exists | `paths` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#rulesexistspaths) |
| rule.exists | `project` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#rulesexistsproject) |
| rule.exists | `regexp` | run | evaluated: either way in every world | [docs](https://docs.gitlab.com/ci/yaml/#rulesexistsregexp) |
| job.allow_failure | `exit_codes` | gate | costs credit: `exit_codes:` of any value | [docs](https://docs.gitlab.com/ci/yaml/#allow_failureexit_codes) |
| job.only | `refs` | run | evaluated: a key of `only:` or `except:` off `gitlab.only` makes the job non-gating | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#onlyrefs--exceptrefs) |
| job.only | `variables` | run | evaluated: over the worlds; a variable it reads is no guard in the script of the job; a key of `only:` or `except:` off `gitlab.only` makes the job non-gating | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#onlyvariables--exceptvariables) |
| job.only | `changes` | run | neutral (open): can keep the job from running; not evaluated, trusted; `changes` and `kubernetes` depend on the commit and the project (either way) | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#onlychanges--exceptchanges) |
| job.only | `kubernetes` | run | neutral (open): can keep the job from running; not evaluated, trusted; `changes` and `kubernetes` depend on the commit and the project (either way) | [docs](https://docs.gitlab.com/ci/yaml/deprecated_keywords/#onlykubernetes--exceptkubernetes) |
| job.inherit | `default` | code | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#inheritdefault) |
| job.inherit | `variables` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#inheritvariables) |
| job.parallel | `matrix` | var | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#parallelmatrix) |
| job.needs | `job` | run | evaluated | [docs](https://docs.gitlab.com/ci/yaml/#needs) |
| job.needs | `artifacts` | neutral | neutral: a need of another pipeline or project names no job of this file | [docs](https://docs.gitlab.com/ci/yaml/#needsartifacts) |
| job.needs | `optional` | run | evaluated: waited for as any need (the docs let the job start without it only when the job is not in the pipeline, and a manual job is in it) | [docs](https://docs.gitlab.com/ci/yaml/#needsoptional) |
| job.needs | `parallel` | run | neutral (open): can keep the job from running; not evaluated, trusted; a need of another pipeline or project names no job of this file | [docs](https://docs.gitlab.com/ci/yaml/#needsparallelmatrix) |
| job.needs | `project` | neutral | neutral: a need of another pipeline or project names no job of this file | [docs](https://docs.gitlab.com/ci/yaml/#needsproject) |
| job.needs | `pipeline` | run | neutral (open): can keep the job from running; not evaluated, trusted; a need of another pipeline or project names no job of this file | [docs](https://docs.gitlab.com/ci/yaml/#needspipeline) |
| job.trigger | `project` | code | neutral | [docs](https://docs.gitlab.com/ci/yaml/#triggerproject) |
| job.trigger | `branch` | code | neutral | [docs](https://docs.gitlab.com/ci/yaml/#triggerproject) |
| job.trigger | `include` | code | neutral | [docs](https://docs.gitlab.com/ci/yaml/#triggerinclude) |
| job.trigger | `strategy` | gate | neutral (open): can let the job's failure pass; not evaluated, trusted | [docs](https://docs.gitlab.com/ci/yaml/#triggerstrategy) |
| job.trigger | `forward` | var | neutral | [docs](https://docs.gitlab.com/ci/yaml/#triggerforward) |
| job.trigger | `inputs` | var | neutral | [docs](https://docs.gitlab.com/ci/yaml/#triggerinputs) |
| job.run | `name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job.run | `script` | code | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job.run | `step` | code | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job.run | `env` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job.run | `inputs` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#run) |
| job.hooks | `pre_get_sources_script` | code | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#hookspre_get_sources_script) |
| job.inputs | `default` | var | costs credit: a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#inputsdefault) |
| job.inputs | `type` | var | costs credit: a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#inputstype) |
| job.inputs | `description` | neutral | costs credit: a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#inputsdescription) |
| job.inputs | `options` | var | costs credit: a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#inputsoptions) |
| job.inputs | `regex` | var | costs credit: a job with `inputs:` is not on the list of a job | [docs](https://docs.gitlab.com/ci/yaml/#inputsregex) |
| job.retry | `max` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#retrywhen) |
| job.retry | `when` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#retrywhen) |
| job.retry | `exit_codes` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#retryexit_codes) |
| job.environment | `name` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmentname) |
| job.environment | `url` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmenturl) |
| job.environment | `on_stop` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmenton_stop) |
| job.environment | `action` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmentaction) |
| job.environment | `auto_stop_in` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmentauto_stop_in) |
| job.environment | `kubernetes` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmentkubernetes) |
| job.environment | `deployment_tier` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#environmentdeployment_tier) |
| job.artifacts | `paths` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactspaths) |
| job.artifacts | `exclude` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsexclude) |
| job.artifacts | `expire_in` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsexpire_in) |
| job.artifacts | `expose_as` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsexpose_as) |
| job.artifacts | `name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsname) |
| job.artifacts | `public` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactspublic) |
| job.artifacts | `access` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsaccess) |
| job.artifacts | `reports` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/variables/#cicd-variable-precedence) |
| job.artifacts | `untracked` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactsuntracked) |
| job.artifacts | `when` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#artifactswhen) |
| job.cache | `paths` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cachepaths) |
| job.cache | `key` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cachekey) |
| job.cache | `untracked` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cacheuntracked) |
| job.cache | `unprotect` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cacheunprotect) |
| job.cache | `when` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cachewhen) |
| job.cache | `policy` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cachepolicy) |
| job.cache | `fallback_keys` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#cachefallback_keys) |
| job.image | `name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#imagename) |
| job.image | `entrypoint` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#imageentrypoint) |
| job.image | `docker` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#imagedocker) |
| job.image | `kubernetes` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#imagekubernetes) |
| job.image | `pull_policy` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#imagepull_policy) |
| job.services | `name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicesname) |
| job.services | `alias` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicesalias) |
| job.services | `docker` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicesdocker) |
| job.services | `kubernetes` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#serviceskubernetes) |
| job.services | `entrypoint` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicesentrypoint) |
| job.services | `command` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicescommand) |
| job.services | `variables` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicesvariables) |
| job.services | `pull_policy` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#servicespull_policy) |
| job.secrets | `vault` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretsvault) |
| job.secrets | `gcp_secret_manager` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretsgcp_secret_manager) |
| job.secrets | `gitlab_secrets_manager` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretsgitlab_secrets_manager) |
| job.secrets | `azure_key_vault` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretsazure_key_vault) |
| job.secrets | `file` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretsfile) |
| job.secrets | `token` | var | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#secretstoken) |
| job.pages | `publish` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#pagespublish) |
| job.pages | `path_prefix` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#pagespath_prefix) |
| job.pages | `expire_in` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#pagesexpire_in) |
| job.release | `tag_name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasetag_name) |
| job.release | `tag_message` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasetag_message) |
| job.release | `name` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasename) |
| job.release | `description` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasedescription) |
| job.release | `ref` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releaseref) |
| job.release | `milestones` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasemilestones) |
| job.release | `released_at` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releasereleased_at) |
| job.release | `assets` | neutral | neutral: below a key of the job that is on the list; **costs credit**: a YAML tag in it | [docs](https://docs.gitlab.com/ci/yaml/#releaseassetslinks) |
| any | `!reference` | code | evaluated: `!reference` in `script`, `before_script`, `after_script`, `rules` and `parallel` (one that names nothing makes the job non-gating); **costs credit**: in any other key, `run:` among them | [docs](https://docs.gitlab.com/ci/yaml/yaml_optimization/#reference-tags) |

## Travis CI

| position | key | can | reading | documentation |
|---|---|---|---|---|
| root | `language` | code | evaluated: one value is a constant of the conditions (`TravisWalker::facts()`; `os` is `linux` and `language` is `ruby` when the file names none); `os` with several values makes one job for each | [docs](https://docs.travis-ci.com/user/job-lifecycle/#customize-the-build-phase) |
| root | `os` | var | evaluated: one value is a constant of the conditions (`TravisWalker::facts()`; `os` is `linux` and `language` is `ruby` when the file names none); `os` with several values makes one job for each | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `dist` | var | evaluated: one value is a constant of the conditions (`TravisWalker::facts()`; `os` is `linux` and `language` is `ruby` when the file names none); `os` with several values makes one job for each | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `arch` | var | evaluated: an expansion key makes one job for each value; an included job takes the first value it does not set | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `stack` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `sudo` | var | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `import` | code | evaluated | [docs](https://docs.travis-ci.com/user/build-config-imports/) |
| root | `env` | var | evaluated | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `compiler` | var | evaluated: an expansion key makes one job for each value; an included job takes the first value it does not set | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `osx_image` | var | evaluated: an expansion key makes one job for each value; an included job takes the first value it does not set | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `<language version keys>` | var | evaluated: an expansion key makes one job for each value; an included job takes the first value it does not set | [docs](https://docs.travis-ci.com/user/build-matrix/#matrix-expansion) |
| root | `composer_args` | code | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `stages` | run | evaluated | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/#conditional-stages) |
| root | `jobs` | code | evaluated | [docs](https://docs.travis-ci.com/user/build-matrix/) |
| root | `notifications` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `version` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `vm` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `conditions` | run | evaluated | [docs](https://docs.travis-ci.com/user/conditions-v1) |
| root | `filter_secrets` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `trace` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `perforce_test_path` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `vault` | var | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| root | `keep_netrc` | neutral | neutral: a key Travis does not know is ignored with a warning | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `if` | run | evaluated: the build's and the job's `if:` with the stage's, in one world; a variable an `env(NAME)` reads is no guard in the scripts | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/) |
| job | `branches` | run | evaluated: as the `branches:` of the file | [docs](https://docs.travis-ci.com/user/customizing-the-build/#safelist-or-blocklist-branches) |
| job | `before_install` | code | evaluated: the items run in one build script: an item with `exit`, `exit 0` or `exit $X` makes the items after it non-gating | [docs](https://docs.travis-ci.com/user/job-lifecycle/#breaking-the-build) |
| job | `install` | code | evaluated: the items run in one build script: an item with `exit`, `exit 0` or `exit $X` makes the items after it non-gating | [docs](https://docs.travis-ci.com/user/job-lifecycle/#customize-the-installation-phase) |
| job | `before_script` | code | evaluated: the items run in one build script: an item with `exit`, `exit 0` or `exit $X` makes the items after it non-gating | [docs](https://docs.travis-ci.com/user/job-lifecycle/#breaking-the-build) |
| job | `script` | code | evaluated: the items run in one build script: an item with `exit`, `exit 0` or `exit $X` makes the items after it non-gating | [docs](https://docs.travis-ci.com/user/job-lifecycle/#customize-the-build-phase) |
| job | `before_cache` | gate | evaluated | [docs](https://github.com/travis-ci/travis-build/blob/master/lib/travis/build/stages.rb) |
| job | `after_success` | gate | evaluated | [docs](https://docs.travis-ci.com/user/job-lifecycle/#breaking-the-build) |
| job | `after_failure` | gate | evaluated | [docs](https://docs.travis-ci.com/user/job-lifecycle/#breaking-the-build) |
| job | `after_script` | gate | evaluated | [docs](https://docs.travis-ci.com/user/job-lifecycle/#breaking-the-build) |
| job | `before_deploy` | code | evaluated | [docs](https://docs.travis-ci.com/user/job-lifecycle/#code-deployment) |
| job | `deploy` | code | neutral | [docs](https://docs.travis-ci.com/user/job-lifecycle/#code-deployment) |
| job | `after_deploy` | gate | evaluated | [docs](https://docs.travis-ci.com/user/job-lifecycle/#code-deployment) |
| job | `addons` | code | neutral | [docs](https://github.com/travis-ci/travis-build/blob/master/lib/travis/build/stages/custom.rb) |
| job | `cache` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `git` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `services` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `group` | var | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `virt` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `workspaces` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| job | `keys` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs | `include` | code | evaluated | [docs](https://docs.travis-ci.com/user/build-matrix/#explicitly-including-jobs) |
| jobs | `exclude` | run | evaluated | [docs](https://docs.travis-ci.com/user/build-matrix/#exclude-jobs) |
| jobs | `allow_failures` | gate | evaluated | [docs](https://docs.travis-ci.com/user/build-matrix/#allow-rows-to-fail) |
| jobs | `fast_finish` | gate | neutral (open): can let the job's failure pass; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/build-matrix/#use-fast-finish) |
| jobs.include | `name` | neutral | neutral | [docs](https://docs.travis-ci.com/user/build-matrix/) |
| jobs.include | `stage` | run | evaluated: the stage of the entry, else of the entry before it, else `test` | [docs](https://docs.travis-ci.com/user/build-stages/) |
| jobs.include | `if` | run | evaluated: with the `if:` of the build and of the stage, in one world; a variable an `env(NAME)` reads is no guard in the scripts | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/#conditional-jobs) |
| jobs.include | `allow_failure` | gate | evaluated: any value but `false` lets the job fail (the travis-yml schema; the pages do not describe it) | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs.include | `env` | var | evaluated: the job's own variables, also in the root phases it takes | [docs](https://docs.travis-ci.com/user/build-stages/#build-stages-and-build-matrix-expansion) |
| jobs.include | `<matrix keys: os, dist, arch, language, compiler, osx_image, php, ...>` | var | evaluated: the job's values (the first value of the root for one it does not set); `os`, `language`, `dist` are constants of its conditions | [docs](https://docs.travis-ci.com/user/build-matrix/#explicitly-included-jobs-inherit-the-first-value-in-the-array) |
| jobs.include | `<job keys: script, install, before_*, after_*, deploy, addons, cache, git, services, branches, group, virt, workspaces, keys>` | code | evaluated: the phases of the job; one it does not set is taken from the root when the root makes no job of its own | [docs](https://docs.travis-ci.com/user/build-stages/) |
| jobs.include | `sudo` | var | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs.include | `vm` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs.include | `vault` | var | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs.include | `keep_netrc` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| jobs.exclude | `<job attributes: language, os, dist, arch, osx_image, sudo, vm, env, compiler, branches, name, stage, keep_netrc, language version keys, job keys>` | run | evaluated: an entry matches every job that has the value of each of its keys | [docs](https://docs.travis-ci.com/user/build-matrix/#exclude-jobs) |
| jobs.exclude | `if` | run | evaluated: an entry matches every job that has the value of each of its keys | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/#conditionally-excluding-jobs) |
| jobs.allow_failures | `<job attributes: language, os, dist, arch, osx_image, sudo, vm, env, compiler, branches, name, stage, keep_netrc, language version keys, job keys>` | gate | evaluated: an entry matches every job that has the value of each of its keys | [docs](https://docs.travis-ci.com/user/build-matrix/#match-jobs-with-allow_failures) |
| jobs.allow_failures | `if` | gate | evaluated: an entry matches every job that has the value of each of its keys | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/#conditionally-allowing-jobs-to-fail) |
| jobs.allow_failures | `branch` | gate | evaluated: an entry matches every job that has the value of each of its keys | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| stage | `name` | neutral | evaluated | [docs](https://docs.travis-ci.com/user/build-stages/) |
| stage | `if` | run | evaluated: with the `if:` of the build and of the job, in one world; a variable an `env(NAME)` reads is no guard in the scripts | [docs](https://docs.travis-ci.com/user/conditional-builds-stages-jobs/#conditional-stages) |
| env | `global` | var | evaluated: `global` then `jobs`, the last assignment wins; a `secure:` entry names nothing that is read | [docs](https://docs.travis-ci.com/user/environment-variables/#global-variables) |
| env | `jobs` | var | evaluated: `global` then `jobs`, the last assignment wins; a `secure:` entry names nothing that is read | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| env | `secure` | var | evaluated: `global` then `jobs`, the last assignment wins; a `secure:` entry names nothing that is read | [docs](https://docs.travis-ci.com/user/environment-variables/) |
| branches | `only` | run | evaluated: some branch must pass (`CiPatterns::someName()`) | [docs](https://docs.travis-ci.com/user/customizing-the-build/#safelist-or-blocklist-branches) |
| branches | `except` | run | evaluated: some branch must pass (`CiPatterns::someName()`) | [docs](https://docs.travis-ci.com/user/customizing-the-build/#safelist-or-blocklist-branches) |
| import | `source` | code | costs credit: the imported configuration is not read, and the file is not credited | [docs](https://docs.travis-ci.com/user/build-config-imports/) |
| import | `mode` | code | costs credit: the imported configuration is not read, and the file is not credited | [docs](https://docs.travis-ci.com/user/build-config-imports/#merge-modes) |
| import | `if` | run | costs credit: the imported configuration is not read, and the file is not credited | [docs](https://docs.travis-ci.com/user/build-config-imports/#conditional-imports) |
| deploy | `provider` | code | neutral | [docs](https://docs.travis-ci.com/user/deployment/) |
| deploy | `script` | code | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| deploy | `on` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy | `allow_failure` | gate | neutral (open): can let the job's failure pass; not evaluated, trusted | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| deploy | `run` | code | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| deploy | `skip_cleanup` | neutral | neutral | [docs](https://docs.travis-ci.com/user/deployment/#upload-files-and-the-skip_cleanup-method) |
| deploy | `cleanup` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| deploy | `edge` | neutral | neutral | [docs](https://github.com/travis-ci/travis-yml/blob/master/schema.json) |
| deploy.on | `branch` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy.on | `all_branches` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy.on | `repo` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy.on | `condition` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy.on | `tags` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| deploy.on | `<language version: jdk, node, perl, php, python, ruby, scala, go>` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.travis-ci.com/user/deployment/#conditional-releases) |
| condition | `type` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `branch` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `tag` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `repo` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `fork` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `commit_message` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `sender` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `head_repo` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `head_branch` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `os` | var | evaluated: the value the file gives the job, when it gives one (`TravisWalker::facts()`) | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `language` | var | evaluated: the value the file gives the job, when it gives one (`TravisWalker::facts()`) | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `sudo` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `dist` | var | evaluated: the value the file gives the job, when it gives one (`TravisWalker::facts()`) | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `group` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#integration) |
| condition | `env(NAME)` | var | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#function-calls) |
| condition | `concat(a, b, ...)` | var | costs credit: not read: `CiConditionParser` parses no call but `env(NAME)`, so a condition with `concat()` is unread (`CiConditionsTest`) | [docs](https://docs.travis-ci.com/user/conditions-v1#function-calls) |
| condition | `operators` | run | evaluated: `CiConditionParser` (Travis dialect); **costs credit**: `concat()`, `IS true/false`, a pattern outside `CiPatterns` | [docs](https://docs.travis-ci.com/user/conditions-v1#boolean-operators) |

## CircleCI

| position | key | can | reading | documentation |
|---|---|---|---|---|
| root | `version` | neutral | neutral: `orbs:` and `setup: true` are recorded as externals; a key CircleCI does not know holds anchors | [docs](https://circleci.com/docs/reference/configuration-reference/#version) |
| root | `setup` | code | neutral: `orbs:` and `setup: true` are recorded as externals; a key CircleCI does not know holds anchors | [docs](https://circleci.com/docs/reference/configuration-reference/#setup) |
| root | `orbs` | code | neutral: `orbs:` and `setup: true` are recorded as externals; a key CircleCI does not know holds anchors | [docs](https://circleci.com/docs/reference/configuration-reference/#orbs) |
| root | `functions` | code | neutral: `orbs:` and `setup: true` are recorded as externals; a key CircleCI does not know holds anchors | [docs](https://circleci.com/docs/reference/configuration-reference/#functions) |
| root | `commands` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#commands) |
| root | `parameters` | var | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#parameters-pipeline) |
| root | `executors` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| root | `jobs` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#jobs) |
| root | `job-groups` | code | neutral: `orbs:` and `setup: true` are recorded as externals; a key CircleCI does not know holds anchors | [docs](https://circleci.com/docs/reference/configuration-reference/#job-groups) |
| root | `workflows` | run | evaluated | [docs](https://circleci.com/docs/guides/orchestrate/workflows/) |
| orb | `executors` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#orbs) |
| orb | `commands` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#orbs) |
| orb | `jobs` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#orbs) |
| command | `steps` | code | evaluated: read when a step reaches the command; a key of the command off `circleci.command` makes its steps non-gating | [docs](https://circleci.com/docs/reference/configuration-reference/#commands) |
| command | `parameters` | var | costs credit: a condition of the command that reads `<< parameters.x >>` is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#commands) |
| command | `description` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#commands) |
| parameter | `type` | var | evaluated: the default of a parameter is its value unless the workflow entry passes one; a job parameter without one must be passed | [docs](https://circleci.com/docs/reference/reusing-config/#parameter-syntax) |
| parameter | `default` | var | evaluated: the default of a parameter is its value unless the workflow entry passes one; a job parameter without one must be passed | [docs](https://circleci.com/docs/reference/reusing-config/#parameter-syntax) |
| parameter | `description` | neutral | evaluated: the default of a parameter is its value unless the workflow entry passes one; a job parameter without one must be passed | [docs](https://circleci.com/docs/reference/reusing-config/#parameter-syntax) |
| parameter | `enum` | var | evaluated: the default of a parameter is its value unless the workflow entry passes one; a job parameter without one must be passed | [docs](https://circleci.com/docs/reference/reusing-config/#parameter-types) |
| executor | `docker` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `machine` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `macos` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `windows` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `resource_class` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `shell` | code | evaluated: the shell of the runs of a job that names the executor, unless the job sets its own | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `working_directory` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `environment` | var | evaluated: the variables of the jobs that name the executor, below the job's own | [docs](https://circleci.com/docs/reference/configuration-reference/#executors) |
| executor | `parameters` | var | neutral | [docs](https://circleci.com/docs/reference/reusing-config/) |
| job | `type` | run | costs credit: not on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#job-type) |
| job | `docker` | neutral | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `machine` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `macos` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `executor` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `shell` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `parameters` | var | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#parameters-job) |
| job | `steps` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `working_directory` | code | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://circleci.com/docs/reference/configuration-reference/#job-name) |
| job | `parallelism` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#parallelism) |
| job | `environment` | var | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#environment) |
| job | `branches` | run | costs credit: not on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#branches-deprecated) |
| job | `resource_class` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#resourceclass) |
| job | `retention` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#retention) |
| job | `circleci_ip_ranges` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#circleciipranges) |
| job | `plan_name` | neutral | costs credit: not on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#job-type) |
| job | `validation` | neutral | costs credit: not on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#release-job-validation) |
| job.docker | `image` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `name` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `entrypoint` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `command` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `user` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `environment` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `auth` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `aws_auth` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `gcp_auth` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.docker | `prefer_same_region` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#docker) |
| job.machine | `image` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#machine) |
| job.machine | `docker_layer_caching` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#machine) |
| job.macos | `xcode` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#macos) |
| job.macos | `code_signing` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#macos) |
| step | `run` | code | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step | `when` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-step) |
| step | `unless` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-step) |
| step | `<command, orb command or function alias>` | code | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/reusing-config/) |
| step | `checkout` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#checkout) |
| step | `setup_remote_docker` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#setupremotedocker) |
| step | `save_cache` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#savecache) |
| step | `restore_cache` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#restorecache) |
| step | `with_tool_cache` | code | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#withtoolcache) |
| step | `deploy` | code | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step | `store_artifacts` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-attribute) |
| step | `store_test_results` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#storetestresults) |
| step | `persist_to_workspace` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#persisttoworkspace) |
| step | `attach_workspace` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#attachworkspace) |
| step | `add_ssh_keys` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#add-ssh-keys) |
| step | `install_signing_bundle` | neutral | neutral: a step of another kind runs no command of the file that is read | [docs](https://circleci.com/docs/reference/configuration-reference/#install-signing-bundle) |
| step.run | `command` | code | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `name` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `shell` | code | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#default-shell-options) |
| step.run | `environment` | var | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `background` | gate | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#background-commands) |
| step.run | `working_directory` | code | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `no_output_timeout` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `when` | run | evaluated: `when` other than `on_success`/`always` and `background` other than `false` do not gate; `working_directory` is a `cd` | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-attribute) |
| step.run | `max_auto_reruns` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `auto_rerun_delay` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#run) |
| step.run | `teardown` | code | costs credit: not on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#teardown) |
| step.when | `condition` | run | evaluated: `condition` by `CircleciLogic`, `steps` read | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-step) |
| step.when | `steps` | code | evaluated: `condition` by `CircleciLogic`, `steps` read | [docs](https://circleci.com/docs/reference/configuration-reference/#the-when-step) |
| step.checkout | `method` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#checkout) |
| step.checkout | `path` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#checkout) |
| step.setup_remote_docker | `docker_layer_caching` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#setupremotedocker) |
| step.setup_remote_docker | `prefer_same_region` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#setupremotedocker) |
| step.setup_remote_docker | `version` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#setupremotedocker) |
| step.save_cache | `paths` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#savecache) |
| step.save_cache | `key` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#savecache) |
| step.save_cache | `name` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#savecache) |
| step.save_cache | `when` | run | neutral (open): can keep the step from running; not evaluated, trusted | [docs](https://circleci.com/docs/reference/configuration-reference/#savecache) |
| step.restore_cache | `key` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#restorecache) |
| step.restore_cache | `keys` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#restorecache) |
| step.restore_cache | `name` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#restorecache) |
| step.with_tool_cache | `tool` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#withtoolcache) |
| step.with_tool_cache | `steps` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#withtoolcache) |
| step.store_artifacts | `path` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#storeartifacts) |
| step.store_artifacts | `destination` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#storeartifacts) |
| step.store_test_results | `path` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#storetestresults) |
| step.persist_to_workspace | `root` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#persisttoworkspace) |
| step.persist_to_workspace | `paths` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#persisttoworkspace) |
| step.attach_workspace | `at` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#attachworkspace) |
| step.add_ssh_keys | `fingerprints` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#add-ssh-keys) |
| job-group | `jobs` | code | costs credit: not a key of a job that is on the list | [docs](https://circleci.com/docs/reference/configuration-reference/#group-name) |
| workflows | `version` | neutral | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#workflow-version) |
| workflows | `<workflow_name>` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#workflowname) |
| workflow | `jobs` | code | evaluated: `CircleciLogic` over the defaults of the pipeline parameters | [docs](https://circleci.com/docs/reference/configuration-reference/#jobs-in-workflow) |
| workflow | `triggers` | run | neutral (open): can keep the job from running (a workflow with `triggers:` runs on its schedule); not evaluated, trusted; on the list of its position | [docs](https://circleci.com/docs/reference/configuration-reference/#triggers) |
| workflow | `when` | run | evaluated: `CircleciLogic` over the defaults of the pipeline parameters, for each entry with the facts of its pipeline, and joined to the conditions of the steps | [docs](https://circleci.com/docs/reference/configuration-reference/#using-when-in-workflows) |
| workflow | `unless` | run | evaluated: `CircleciLogic` over the defaults of the pipeline parameters, for each entry with the facts of its pipeline, and joined to the conditions of the steps | [docs](https://circleci.com/docs/reference/configuration-reference/#using-when-in-workflows) |
| workflow | `max_auto_reruns` | neutral | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#workflows) |
| workflow.trigger | `schedule` | run | neutral (open): can keep the job from running; not evaluated, trusted; a scheduled workflow runs its jobs | [docs](https://circleci.com/docs/guides/orchestrate/workflows/) |
| workflow.trigger.schedule | `cron` | run | neutral (open): can keep the job from running; not evaluated, trusted; a scheduled workflow runs its jobs | [docs](https://circleci.com/docs/reference/configuration-reference/#cron) |
| workflow.trigger.schedule | `filters` | run | neutral (open): can keep the job from running; not evaluated, trusted; a scheduled workflow runs its jobs | [docs](https://circleci.com/docs/reference/configuration-reference/#schedule-branches) |
| workflow.job | `requires` | run | evaluated: read for the pipelines of a branch and of a tag apart: a job waits when, in each, it or a job it requires does not run (`CircleciLogic::kinds()`); a job takes the facts of the jobs it requires, and never runs when they contradict | [docs](https://circleci.com/docs/reference/configuration-reference/#requires) |
| workflow.job | `name` | neutral | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#name) |
| workflow.job | `context` | var | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#context) |
| workflow.job | `type` | run | costs credit: the job does not run by itself (`type:`), or its parameters are not followed (`matrix:`) | [docs](https://circleci.com/docs/guides/orchestrate/workflows/) |
| workflow.job | `filters` | run | evaluated: a job without tag filters does not run for tags, and is read with `pipeline.git.tag` empty (and `pipeline.git.branch` its one literal branch); a tag-only job is read with no branch | [docs](https://circleci.com/docs/reference/configuration-reference/#jobfilters) |
| workflow.job | `matrix` | var | costs credit: the job does not run by itself (`type:`), or its parameters are not followed (`matrix:`) | [docs](https://circleci.com/docs/reference/configuration-reference/#matrix) |
| workflow.job | `pre-steps` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#pre-steps-and-post-steps) |
| workflow.job | `post-steps` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#pre-steps-and-post-steps) |
| workflow.job | `serial-group` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://circleci.com/docs/reference/configuration-reference/#serial-group) |
| workflow.job | `override-with` | code | neutral | [docs](https://circleci.com/docs/reference/configuration-reference/#override-with) |
| workflow.job | `<job parameter>` | var | evaluated: any other key is a parameter the entry passes its job; a parameter of the job without a default that the entry does not pass makes the job non-gating | [docs](https://circleci.com/docs/reference/reusing-config/) |
| workflow.job.filters | `branches` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#branches) |
| workflow.job.filters | `tags` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#tags) |
| workflow.job.filters.branches | `only` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#branches) |
| workflow.job.filters.branches | `ignore` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#branches) |
| workflow.job.filters.tags | `only` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#tags) |
| workflow.job.filters.tags | `ignore` | run | evaluated: some branch or tag must pass, patterns match the whole name, a pipeline is for a branch or for a tag; **costs credit**: an expression, a key that is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#tags) |
| workflow.job.matrix | `parameters` | var | costs credit | [docs](https://circleci.com/docs/reference/configuration-reference/#matrix) |
| workflow.job.matrix | `exclude` | run | costs credit | [docs](https://circleci.com/docs/reference/configuration-reference/#matrix) |
| workflow.job.matrix | `alias` | neutral | costs credit | [docs](https://circleci.com/docs/reference/configuration-reference/#matrix) |
| logic | `and` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#logic-statements) |
| logic | `or` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#logic-statements) |
| logic | `not` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#logic-statements) |
| logic | `equal` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#logic-statements) |
| logic | `matches` | run | evaluated | [docs](https://circleci.com/docs/reference/configuration-reference/#logic-statements) |
| expression | `operators` | run | costs credit: a condition that is an expression in a string is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#expression-operators) |
| expression | `pipeline.* values` | var | costs credit: a condition that is an expression in a string is not read | [docs](https://circleci.com/docs/reference/configuration-reference/#using-expressions-in-your-configuration) |

## Jenkins (declarative pipeline)

| position | key | can | reading | documentation |
|---|---|---|---|---|
| pipeline | `agent` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent) |
| pipeline | `stages` | code | evaluated: `post` does not gate | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#stages) |
| pipeline | `post` | run | evaluated: `post` does not gate | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post) |
| pipeline | `environment` | var | evaluated: `post` does not gate | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#environment) |
| pipeline | `options` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| pipeline | `parameters` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| pipeline | `triggers` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#triggers) |
| pipeline | `tools` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#tools) |
| pipeline | `libraries` | code | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/shared-libraries/) |
| stage | `(name)` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#stage) |
| stage | `steps` | code | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#steps) |
| stage | `stages` | code | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#sequential-stages-example) |
| stage | `parallel` | code | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parallel) |
| stage | `matrix` | var | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#declarative-matrix) |
| stage | `failFast` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parallel) |
| stage | `when` | run | evaluated: one guard on the run (`JenkinsWhen`); **costs credit**: anything else | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| stage | `input` | run | costs credit: what stands after an `input` waits for a person | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| stage | `agent` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent) |
| stage | `environment` | var | evaluated | [docs](https://github.com/jenkinsci/pipeline-model-definition-plugin/blob/master/pipeline-model-definition/src/main/resources/org/jenkinsci/plugins/pipeline/modeldefinition/ModelInterpreter.groovy) |
| stage | `options` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| stage | `tools` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#tools) |
| stage | `post` | run | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post) |
| post | `always` | code | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `changed` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `fixed` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `regression` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `aborted` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `failure` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `success` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `unstable` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `unsuccessful` | run | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| post | `cleanup` | code | evaluated: nothing in a `post` block gates | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#post-conditions) |
| options | `buildDiscarder` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `checkoutToSubdirectory` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `disableConcurrentBuilds` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `disableResume` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `newContainerPerStage` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `overrideIndexTriggers` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `preserveStashes` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `quietPeriod` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `retry` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `skipDefaultCheckout` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `skipStagesAfterUnstable` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `timeout` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `timestamps` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `parallelsAlwaysFailFast` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `disableRestartFromStage` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| options | `<plugin options/wrappers>` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#options) |
| parameters | `string` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| parameters | `text` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| parameters | `booleanParam` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| parameters | `choice` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| parameters | `password` | var | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#parameters) |
| triggers | `cron` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#triggers) |
| triggers | `pollSCM` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#triggers) |
| triggers | `upstream` | run | neutral (open): can keep the stage from running; not evaluated, trusted | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#triggers) |
| input | `message` | neutral | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| input | `id` | neutral | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| input | `ok` | neutral | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| input | `submitter` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| input | `submitterParameter` | var | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| input | `parameters` | var | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#input) |
| when | `branch` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `buildingTag` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `changelog` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `changeset` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `changeRequest` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `environment` | run | evaluated: of a variable the file does not set, which is then no guard in the scripts; **costs credit**: of one it sets | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `equals` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `expression` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `tag` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `not` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `allOf` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `anyOf` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `triggeredBy` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `beforeAgent` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `beforeInput` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| when | `beforeOptions` | run | evaluated: one guard, or `anyOf` of guards | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#when) |
| matrix | `axes` | var | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-axes) |
| matrix | `stages` | code | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-stages) |
| matrix | `excludes` | run | costs credit: which cells are left is not followed | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-excludes) |
| matrix | `when` | run | evaluated: as the `when` of a stage, one guard on the run (`JenkinsWhen`); **costs credit**: anything else | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `environment` | var | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `input` | run | costs credit: as the `input` of a stage, what stands after it waits for a person (`JenkinsWhen::isInput()`) | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `agent` | neutral | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `options` | neutral | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `post` | run | evaluated: as the `post` of a stage, nothing in a `post` block gates (`JenkinsBlocks`) | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix | `tools` | neutral | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-cell-directives) |
| matrix.axis | `name` | var | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-axes) |
| matrix.axis | `values` | var | neutral: `matrix`, `axes` and `axis` run their stages; **costs credit**: a `when` or an `input` in it, as in a stage | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-axes) |
| matrix.exclude.axis | `notValues` | run | costs credit | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#matrix-excludes) |
| agent | `any` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `none` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `label` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `node` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `docker` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `dockerfile` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `kubernetes` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `customWorkspace` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `reuseNode` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| agent | `args` | neutral | neutral | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#agent-parameters) |
| step | `sh` | code | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/#sh-shell-script) |
| step | `bat` | code | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/#bat-windows-batch-script) |
| step | `powershell` | code | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/) |
| step | `pwsh` | code | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/) |
| step.sh | `returnStatus` | gate | evaluated: any value but a literal `false` does not gate | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/#sh-shell-script) |
| step.sh | `returnStdout` | var | neutral | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/#sh-shell-script) |
| step | `script` | code | evaluated | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#script) |
| step | `catchError` | gate | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#catcherror-catch-error-and-set-build-result-to-failure) |
| step.catchError | `buildResult` | gate | evaluated: `buildResult` of `SUCCESS`, `UNSTABLE` or `null` does not gate | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#catcherror-catch-error-and-set-build-result-to-failure) |
| step.catchError | `stageResult` | gate | evaluated: `buildResult` of `SUCCESS`, `UNSTABLE` or `null` does not gate | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#catcherror-catch-error-and-set-build-result-to-failure) |
| step.catchError | `catchInterruptions` | gate | evaluated: `buildResult` of `SUCCESS`, `UNSTABLE` or `null` does not gate | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#catcherror-catch-error-and-set-build-result-to-failure) |
| step | `warnError` | gate | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#warnerror-catch-error-and-set-build-and-stage-result-to-unstable) |
| step | `unstable` | gate | neutral (open): can let the stage's failure pass; not evaluated, trusted; no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#unstable-set-stage-result-to-unstable) |
| step | `error` | run | neutral (open): can keep the stage from running; not evaluated, trusted; no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#error-error-signal) |
| step | `retry` | neutral | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#retry-retry-the-body-up-to-n-times) |
| step | `timeout` | neutral | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#timeout-enforce-time-limit) |
| step | `withEnv` | var | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#withenv-set-environment-variables) |
| step | `dir` | code | evaluated | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/) |
| step | `build` | code | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/pipeline-build-step/) |
| step.build | `propagate` | gate | neutral (open): can let the stage's failure pass; not evaluated, trusted | [docs](https://www.jenkins.io/doc/pipeline/steps/pipeline-build-step/) |
| step.build | `wait` | gate | neutral (open): can let the stage's failure pass; not evaluated, trusted | [docs](https://www.jenkins.io/doc/pipeline/steps/pipeline-build-step/) |
| step | `waitUntil` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `echo` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `sleep` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `stash / unstash` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `deleteDir` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `fileExists / isUnix / pwd / readFile` | var | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `tool` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `mail` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `step / wrap` | code | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/) |
| step | `node / ws` | neutral | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-durable-task-step/) |
| step | `input` | run | costs credit | [docs](https://www.jenkins.io/doc/pipeline/steps/pipeline-input-step/) |
| step | `parallel` | code | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-cps/) |
| step | `stage` | code | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/pipeline-stage-step/) |
| step | `withCredentials` | var | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/pipeline/steps/credentials-binding/) |
| step | `load / library / @Library` | code | neutral: no block of it runs a step that is read; **costs credit**: a block of a step that is not on `JenkinsBlocks::TRANSPARENT` | [docs](https://www.jenkins.io/doc/book/pipeline/shared-libraries/) |
| scripted | `try / catch / finally` | gate | evaluated: a `catch` that does not fail the build swallows the failure | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#scripted-pipeline) |
| scripted | `if / else` | run | costs credit: `if`, `else`, a loop and a closure are blocks that are not known to run their steps | [docs](https://www.jenkins.io/doc/book/pipeline/syntax/#scripted-pipeline) |
| scripted | `currentBuild.result = '...'` | gate | costs credit: `if`, `else`, a loop and a closure are blocks that are not known to run their steps | [docs](https://www.jenkins.io/doc/pipeline/steps/workflow-basic-steps/#catcherror-catch-error-and-set-build-result-to-failure) |

## Semaphore

| position | key | can | reading | documentation |
|---|---|---|---|---|
| root | `version` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#version) |
| root | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name) |
| root | `agent` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#agent) |
| root | `execution_time_limit` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#execution_time_limit) |
| root | `fail_fast` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#fail-fast) |
| root | `queue` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#queue) |
| root | `auto_cancel` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#auto-cancel) |
| root | `global_job_config` | code | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#global-job-config) |
| root | `partial_rerun` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#partial-rerun) |
| root | `blocks` | code | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#blocks) |
| root | `after_pipeline` | code | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#after_pipeline) |
| root | `promotions` | run | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#promotions) |
| agent | `machine` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#machine) |
| agent | `containers` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#containers) |
| agent.machine | `type` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#type) |
| agent.machine | `os_image` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#os-image) |
| agent.container | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name-in-containers) |
| agent.container | `image` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#image-in-containers) |
| agent.container | `env_vars` | var | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#env-vars-in-containers) |
| agent.container | `secrets` | var | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#secrets-in-containers) |
| agent.container | `user` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#user-in-containers) |
| agent.container | `command` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#command-in-containers) |
| agent.container | `entrypoint` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#entrypoint-in-containers) |
| fail_fast | `stop` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#stop-in-fail) |
| fail_fast | `cancel` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#cancel-in-fail) |
| queue | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#direct-in-queue) |
| queue | `scope` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#direct-in-queue) |
| queue | `processing` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#direct-in-queue) |
| queue | `when` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#conditional-in-queue) |
| auto_cancel | `running` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#running-in-auto-cancel) |
| auto_cancel | `queued` | run | neutral (open): can keep the job from running; not evaluated, trusted | [docs](https://docs.semaphore.io/reference/pipeline-yaml#queued-in-auto-cancel) |
| global_job_config | `prologue` | code | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#global-job-config) |
| global_job_config | `epilogue` | gate | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#epilogue-in-task) |
| global_job_config | `secrets` | var | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#global-job-config) |
| global_job_config | `env_vars` | var | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#global-job-config) |
| global_job_config | `priority` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#global-job-config) |
| block | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name-in-blocks) |
| block | `dependencies` | run | neutral (open): can keep the job from running; not evaluated, trusted; on the list of its position | [docs](https://docs.semaphore.io/reference/pipeline-yaml#dependencies-in-blocks) |
| block | `task` | code | evaluated: `skip.when` must be able to fail, `run.when` to hold | [docs](https://docs.semaphore.io/reference/pipeline-yaml#task) |
| block | `skip` | run | evaluated: `skip.when` must be able to fail, `run.when` to hold | [docs](https://docs.semaphore.io/reference/pipeline-yaml#skip-in-blocks) |
| block | `run` | run | evaluated: `skip.when` must be able to fail, `run.when` to hold | [docs](https://docs.semaphore.io/reference/pipeline-yaml#run-in-blocks) |
| block | `partial_rerun` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#partial-rerun-in-blocks) |
| block | `execution_time_limit` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#execution_time_limit) |
| task | `jobs` | code | evaluated: an epilogue does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#jobs) |
| task | `agent` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#agent-in-task) |
| task | `prologue` | code | evaluated: an epilogue does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#prologue-in-task) |
| task | `epilogue` | gate | evaluated: an epilogue does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#epilogue-in-task) |
| task | `env_vars` | var | evaluated: an epilogue does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#env-vars-in-task) |
| task | `secrets` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#secrets-in-task) |
| task.prologue | `commands` | code | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#prologue-in-task) |
| task.prologue | `commands_file` | code | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#commands-file-in-jobs) |
| task.epilogue | `always` | gate | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#epilogue-in-task) |
| task.epilogue | `on_pass` | gate | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#epilogue-in-task) |
| task.epilogue | `on_fail` | gate | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#epilogue-in-task) |
| job | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name-in-jobs) |
| job | `commands` | code | evaluated: `commands_file` is an external; the variables of `matrix` are the file's | [docs](https://docs.semaphore.io/using-semaphore/jobs) |
| job | `commands_file` | code | evaluated: `commands_file` is an external; the variables of `matrix` are the file's | [docs](https://docs.semaphore.io/reference/pipeline-yaml#commands-file-in-jobs) |
| job | `env_vars` | var | evaluated: `commands_file` is an external; the variables of `matrix` are the file's | [docs](https://docs.semaphore.io/reference/pipeline-yaml#env-vars-in-jobs) |
| job | `priority` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#priority-in-jobs) |
| job | `matrix` | var | evaluated: `commands_file` is an external; the variables of `matrix` are the file's | [docs](https://docs.semaphore.io/reference/pipeline-yaml#matrix-in-jobs) |
| job | `parallelism` | var | neutral: on the list of its position; it does not change whether the commands that are read run or gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#parallelism-in-jobs) |
| job | `execution_time_limit` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#execution_time_limit) |
| job.matrix | `env_var` | var | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#matrix-in-jobs) |
| job.matrix | `values` | var | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#matrix-in-jobs) |
| job.priority | `value` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#priority-in-jobs) |
| job.priority | `when` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#priority-in-jobs) |
| env_vars | `name` | var | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#env-vars-in-task) |
| env_vars | `value` | var | evaluated | [docs](https://docs.semaphore.io/reference/pipeline-yaml#env-vars-in-task) |
| secrets | `name` | var | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name-in-secrets) |
| after_pipeline | `task` | code | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#after_pipeline) |
| promotion | `name` | neutral | neutral | [docs](https://docs.semaphore.io/reference/pipeline-yaml#name-in-promotions) |
| promotion | `pipeline_file` | code | evaluated: a promotion that is not automatic does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#pipeline-file-in-promotions) |
| promotion | `auto_promote` | run | neutral (open): can keep the promoted pipeline from running; not evaluated, trusted: any `auto_promote` but a literal false, or a mapping whose `when` is the literal "false", counts as automatic (`SemaphoreWalker::promotesAutomatically()`), so a promotion whose `when` never holds credits the promoted pipeline (N3 of the review of round 24); a promotion that is not automatic does not gate | [docs](https://docs.semaphore.io/reference/pipeline-yaml#auto-promote-in-promotions) |
| promotion | `auto_promote_on` | run | neutral (open): can keep the promoted pipeline from running; not evaluated, trusted: a promotion with `auto_promote_on` counts as automatic whatever its conditions (`SemaphoreWalker::promotesAutomatically()`; N3 of the review of round 24) | [docs](https://docs.semaphore.io/reference/pipeline-yaml#auto-promote-on-in-deprecated) |
| promotion | `parameters` | var | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion | `deployment_target` | run | neutral (open): can keep the promoted pipeline from running; not evaluated, trusted | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion.parameters.env_vars | `name` | var | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion.parameters.env_vars | `required` | var | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion.parameters.env_vars | `options` | var | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion.parameters.env_vars | `default_value` | var | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| promotion.parameters.env_vars | `description` | neutral | neutral | [docs](https://docs.semaphore.io/using-semaphore/promotions) |
| condition | `branch` | var | evaluated: the Travis dialect of `CiConditionParser` (`branch`, `tag`, `=`, `!=`, `=~`, `and`, `or`); **costs credit**: any other form | [docs](https://docs.semaphore.io/reference/conditions-dsl#keywords) |
| condition | `tag` | var | evaluated: the Travis dialect of `CiConditionParser` (`branch`, `tag`, `=`, `!=`, `=~`, `and`, `or`); **costs credit**: any other form | [docs](https://docs.semaphore.io/reference/conditions-dsl#keywords) |
| condition | `pull_request` | var | costs credit: a bare word other than `branch` and `tag` makes the condition unread | [docs](https://docs.semaphore.io/reference/conditions-dsl#keywords) |
| condition | `result` | var | costs credit: a bare word other than `branch` and `tag` makes the condition unread | [docs](https://docs.semaphore.io/reference/conditions-dsl#keywords) |
| condition | `result_reason` | var | costs credit: a bare word other than `branch` and `tag` makes the condition unread | [docs](https://docs.semaphore.io/reference/conditions-dsl#keywords) |
| condition | `change_in(patterns, options)` | run | costs credit: not read | [docs](https://docs.semaphore.io/reference/conditions-dsl#change-in) |
| condition | `operators` | run | evaluated: the Travis dialect of `CiConditionParser` (`branch`, `tag`, `=`, `!=`, `=~`, `and`, `or`); **costs credit**: any other form | [docs](https://docs.semaphore.io/reference/conditions-dsl#operators) |
| condition | `parameters` | var | costs credit: a bare word other than `branch` and `tag` makes the condition unread | [docs](https://docs.semaphore.io/reference/conditions-dsl#parameters) |


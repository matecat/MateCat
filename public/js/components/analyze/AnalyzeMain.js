import React, {useState} from 'react'
import AnalyzeHeader from './AnalyzeHeader'
import AnalyzeChunksResume from './AnalyzeChunksResume'
import ProjectAnalyze from './ProjectAnalyze'
import {SpinnerLoader} from '../common/SpinnerLoader'

const AnalyzeMain = ({volumeAnalysis, project}) => {
  const [jobToScroll, setJobToScroll] = useState()

  const spinnerContainer = {
    position: 'absolute',
    height: '100%',
    width: '100%',
    left: 0,
    zIndex: 3,
  }

  const spinner = (
    <div style={spinnerContainer}>
      <SpinnerLoader label="Loading volume analysis" />
    </div>
  )

  const openAnalysisReport = (idJob) => {
    setJobToScroll(idJob)
  }

  return (
    <div className="layout__container">
      {volumeAnalysis && project ? (
        <div className="project">
          <h3>Volume analysis</h3>
          <AnalyzeHeader
            data={volumeAnalysis.get('summary')}
            project={project}
          />
          {volumeAnalysis.get('jobs').size > 0 ? (
            <>
              <AnalyzeChunksResume
                jobsAnalysis={volumeAnalysis.get('jobs').toJS()}
                project={project}
                status={volumeAnalysis.get('summary').get('status')}
                openAnalysisReport={openAnalysisReport}
              />
              <div className="project-body">
                <h5>Job details</h5>
                <ProjectAnalyze
                  volumeAnalysis={volumeAnalysis.get('jobs')}
                  project={project}
                  status={volumeAnalysis.get('summary').get('status')}
                  jobToScroll={jobToScroll}
                />
              </div>
            </>
          ) : null}
        </div>
      ) : (
        spinner
      )}
    </div>
  )
}

export default AnalyzeMain

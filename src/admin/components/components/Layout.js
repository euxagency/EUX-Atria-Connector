import Header from './Header';

// Page frame shared by every screen: the dark header, then the page content.
const Layout = ({ title, description, actions, children }) => {
  return (
    <div className='atria-connector-page'>
      <Header title={title} description={description} actions={actions} />
      <div className='atria-connector-page-content'>
        {children} {/* This will change dynamically */}
      </div>
    </div>
  );
};

export default Layout;
